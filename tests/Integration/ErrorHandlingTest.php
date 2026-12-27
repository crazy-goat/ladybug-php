<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Config;
use Ladybug\Database;
use Ladybug\Exception\DatabaseException;
use Ladybug\Exception\LadybugException;
use Ladybug\Exception\QueryException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(QueryException::class)]
final class ErrorHandlingTest extends IntegrationTestCase
{
    public function testASyntaxErrorBecomesAQueryExceptionCarryingTheCypher(): void
    {
        $cypher = 'MATCH (p:Person RETURN p';

        try {
            $this->connection->query($cypher);
            self::fail('expected a QueryException');
        } catch (QueryException $e) {
            self::assertSame($cypher, $e->cypher);
            self::assertNotSame('', $e->getMessage(), "liblbug's own diagnostics must be preserved");
            self::assertStringContainsString($cypher, (string) $e);
        }
    }

    public function testAFailedPreparedExecutionCarriesTheCypherAndParameters(): void
    {
        $cypher = 'RETURN $a AS a, $b AS b';
        $statement = $this->connection->prepare($cypher);

        try {
            $statement->execute(['a' => 1]);
            self::fail('expected a QueryException');
        } catch (QueryException $e) {
            self::assertSame($cypher, $e->cypher);
            self::assertSame(['a' => 1], $e->parameters);
            self::assertStringContainsString($cypher, (string) $e);
        }
    }

    public function testAFailedBindKeepsTheParameters(): void
    {
        $cypher = 'RETURN $a AS a';
        $parameters = ['a' => new \stdClass()];

        try {
            $this->connection->query($cypher, $parameters);
            self::fail('expected a QueryException');
        } catch (QueryException $e) {
            self::assertSame($cypher, $e->cypher);
            self::assertSame($parameters, $e->parameters);
        }
    }

    public function testAFailingLaterStatementOfAChainCarriesTheCypher(): void
    {
        $cypher = 'RETURN 1 AS a; MATCH (x:NoSuchTable) RETURN x';

        try {
            $this->connection->queryMultiple($cypher);
            self::fail('expected a QueryException');
        } catch (QueryException $e) {
            self::assertSame($cypher, $e->cypher);
        }
    }

    public function testAFailedParameterisedQueryCarriesTheCypher(): void
    {
        $cypher = 'RETURN $a AS a, $b AS b';

        try {
            $this->connection->query($cypher, ['a' => 1]);
            self::fail('expected a QueryException');
        } catch (QueryException $e) {
            self::assertSame($cypher, $e->cypher);
        }
    }

    public function testAnUnknownTableIsReported(): void
    {
        $this->expectException(QueryException::class);

        $this->connection->query('MATCH (x:Nonexistent) RETURN x');
    }

    public function testAnUnknownPropertyIsReported(): void
    {
        $this->createPersonSchema();

        $this->expectException(QueryException::class);

        $this->connection->query('MATCH (p:Person) RETURN p.nonexistent');
    }

    public function testAPrimaryKeyViolationIsReported(): void
    {
        $this->createPersonSchema();
        $this->connection->run("CREATE (:Person {name: 'Ada', age: 36})");

        $this->expectException(QueryException::class);

        $this->connection->run("CREATE (:Person {name: 'Ada', age: 99})");
    }

    public function testTheConnectionStaysUsableAfterAFailedQuery(): void
    {
        try {
            $this->connection->query('THIS IS NOT CYPHER');
        } catch (QueryException) {
            // expected
        }

        self::assertSame(1, $this->connection->query('RETURN 1 AS ok')->fetchOne());
    }

    public function testTheConnectionStaysUsableAfterAFailedWrite(): void
    {
        $this->createPersonSchema();
        $this->connection->run("CREATE (:Person {name: 'Ada', age: 36})");

        try {
            $this->connection->run("CREATE (:Person {name: 'Ada', age: 99})");
        } catch (QueryException) {
            // expected
        }

        $this->connection->run("CREATE (:Person {name: 'Piotr', age: 40})");
        self::assertSame(2, $this->connection->query('MATCH (p:Person) RETURN count(*)')->fetchOne());
    }

    public function testEveryLibraryExceptionSharesOneInterface(): void
    {
        try {
            $this->connection->query('NOT CYPHER');
            self::fail('expected an exception');
        } catch (LadybugException $e) {
            self::assertInstanceOf(QueryException::class, $e);
        }
    }

    public function testOpeningAnImpossiblePathFails(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/Could not open the database/');

        new Database('/proc/definitely-not-writable/graph.lbdb', connector: self::connectorUnderTest());
    }

    /** @return iterable<string, array{string, ?string, bool, string}> */
    public static function unopenableDatabases(): iterable
    {
        yield 'a missing directory' => ['missing/graph.lbdb', null, false, 'Cannot open file'];
        yield 'a directory' => ['.', null, false, 'Database path cannot be a directory'];
        yield 'a file that is no database' => ['junk.lbdb', str_repeat('junk', 4096), false, 'not a valid Lbug database file'];
        yield 'a truncated file' => ['small.lbdb', 'x', false, 'Reading past the end of the file'];
        // The magic bytes, then a storage version that no release has.
        yield 'a file of a newer format' => ['newer.lbdb', "LBUG\xff" . str_repeat("\0", 8187), false, 'different version'];
        yield 'a missing file, read-only' => ['absent.lbdb', null, true, 'under READ ONLY mode'];
    }

    #[DataProvider('unopenableDatabases')]
    public function testAFailedOpenGivesTheReason(string $name, ?string $contents, bool $readOnly, string $reason): void
    {
        $path = \dirname($this->databasePath()) . '/' . $name;
        if ($contents !== null) {
            file_put_contents($path, $contents);
        }

        try {
            new Database($path, $readOnly ? Config::readOnly() : new Config(), self::connectorUnderTest());
            self::fail('expected a DatabaseException');
        } catch (DatabaseException $e) {
            self::assertStringStartsWith("Could not open the database at \"{$path}\". Check the path", $e->getMessage());
            self::assertStringContainsString(' Reason: ', $e->getMessage());
            self::assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function testOpeningALockedDatabaseGivesTheReason(): void
    {
        $this->expectException(DatabaseException::class);
        // The test holds this database open, so the second open meets liblbug's lock.
        $this->expectExceptionMessageMatches('/ Reason: .*already open/s');

        $this->reopen(new Config());
    }

    public function testAClosedDatabaseRefusesToConnect(): void
    {
        $this->database->close();

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/closed/');

        $this->database->connect();
    }

    public function testAReadOnlyDatabaseRefusesWrites(): void
    {
        $this->createPersonSchema();
        $this->connection->run("CREATE (:Person {name: 'Ada', age: 36})");
        $this->connection->close();

        $this->database->close();

        $readOnly = $this->reopen(Config::readOnly());
        try {
            $connection = $readOnly->connect();
            self::assertSame(1, $connection->query('MATCH (p:Person) RETURN count(*)')->fetchOne());

            $this->expectException(QueryException::class);
            $connection->run("CREATE (:Person {name: 'Nope', age: 1})");
        } finally {
            $readOnly->close();
        }
    }
}
