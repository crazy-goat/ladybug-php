<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Connection;
use Ladybug\Exception\ConnectionException;
use Ladybug\Exception\QueryException;
use Ladybug\QueryResult;
use Ladybug\Tests\Support\ResidentMemory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** Several statements in one call: no error and no result set may get lost. */
final class MultiStatementTest extends IntegrationTestCase
{
    private const FAILING = 'CREATE (:T {id: 1}); CREATE (:T {id: 2}); CREATE (:T {id: 1}); CREATE (:T {id: 3})';

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->run('CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
    }

    /** @return iterable<string, array{string}> */
    public static function calls(): iterable
    {
        yield 'run()' => ['run'];
        yield 'query()' => ['query'];
        yield 'queryMultiple()' => ['queryMultiple'];
    }

    #[DataProvider('calls')]
    public function testAFailedLaterStatementThrowsAndTheEarlierOnesStay(string $call): void
    {
        try {
            $this->connection->{$call}(self::FAILING);
            self::fail('no exception');
        } catch (QueryException $e) {
            self::assertStringContainsString('primary key', $e->getMessage());
            self::assertSame(self::FAILING, $e->cypher);
        }

        self::assertSame(
            [1, 2],
            $this->connection->query('MATCH (t:T) RETURN t.id ORDER BY t.id')->fetchColumn(),
        );
    }

    /** @param list<int> $stored */
    #[TestWith(['RETURN (', []])]
    #[TestWith(['MATCH (x:Nope) RETURN x', [1, 2]])]
    public function testOnlyASyntaxErrorStopsTheEarlierStatements(string $last, array $stored): void
    {
        try {
            $this->connection->run('CREATE (:T {id: 1}); CREATE (:T {id: 2}); ' . $last);
            self::fail('no exception');
        } catch (QueryException) {
        }

        self::assertSame($stored, $this->connection->query('MATCH (t:T) RETURN t.id ORDER BY t.id')->fetchColumn());
    }

    public function testAStatementThatTimesOutAfterTheFirstOneThrows(): void
    {
        $this->connection->setQueryTimeout(100);

        $this->expectException(QueryException::class);
        $this->connection->run('RETURN 1; UNWIND range(1, 3000000) AS i CREATE (:T {id: i})');
    }

    public function testRunReturnsTheRowCountOfTheFirstStatement(): void
    {
        self::assertSame(2, $this->connection->run('UNWIND [1, 2] AS a RETURN a; RETURN 1'));
    }

    public function testASecondNextResultSetIsRefused(): void
    {
        $first = $this->connection->query('RETURN 1; RETURN 2; RETURN 3');
        $second = $first->nextResultSet();
        self::assertNotNull($second);

        try {
            $first->nextResultSet();
            self::fail('no exception');
        } catch (QueryException $e) {
            self::assertSame(
                'nextResultSet() was already called on this result. Call it on the result that it returned.',
                $e->getMessage(),
            );
        }

        $third = $second->nextResultSet();
        self::assertNotNull($third);
        self::assertSame([1, 2, 3], [$first->fetchOne(), $second->fetchOne(), $third->fetchOne()]);
        self::assertNull($third->nextResultSet());
        self::assertNull($third->nextResultSet());
    }

    public function testOnlyTheLastResultOfQueryMultipleHasANextResultSet(): void
    {
        [$first, $last] = $this->connection->queryMultiple('RETURN 1; RETURN 2');
        self::assertNull($last->nextResultSet());

        $this->expectException(QueryException::class);
        $first->nextResultSet();
    }

    public function testAChainOfAThousandStatementsKeepsEverySet(): void
    {
        $cypher = implode('; ', array_map(static fn(int $i): string => "RETURN {$i}", range(1, 1000)));

        $values = [];
        $result = $this->connection->query($cypher);
        do {
            $values[] = $result->fetchOne();
        } while (($result = $result->nextResultSet()) instanceof QueryResult);

        self::assertSame(range(1, 1000), $values);
        self::assertSame(1, $this->connection->run($cypher));
    }

    public function testAResultOfSeveralStatementsIsUnusableOnceItsConnectionIsGone(): void
    {
        $result = $this->connection->query('RETURN 1; RETURN 2');
        $this->connection->close();

        $this->expectException(ConnectionException::class);
        $result->nextResultSet();
    }

    public function testAFailedLaterStatementFreesEveryResult(): void
    {
        if (!ResidentMemory::isAvailable() || getenv('LADYBUG_SANITIZER') !== false) {
            self::markTestSkipped('Resident memory is not a leak signal here.');
        }

        $cypher = str_repeat('UNWIND range(1, 20000) AS i RETURN i; ', 3) . 'CREATE (:T {id: 1}), (:T {id: 1})';
        $fail = static function (Connection $connection) use ($cypher): void {
            try {
                $connection->run($cypher);
                self::fail('no exception');
            } catch (QueryException) {
            }
        };
        for ($i = 0; $i < 30; ++$i) {
            $fail($this->connection);
        }
        $baseline = ResidentMemory::kilobytes();
        for ($i = 0; $i < 300; ++$i) {
            $fail($this->connection);
        }

        self::assertLessThan(16 * 1024, ResidentMemory::kilobytes() - $baseline);
    }
}
