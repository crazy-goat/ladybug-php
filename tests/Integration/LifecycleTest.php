<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Config;
use Ladybug\Connector\Ext\ExtConnector;
use Ladybug\Connector\Ext\ExtHandle;
use Ladybug\Database;
use Ladybug\Exception\ConnectionException;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\QueryException;
use Ladybug\Ext\Result;
use Ladybug\Tests\Fake\FakeHandle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** Resource ownership: what happens on close, on double close, and when handles outlive their parent. */
#[CoversClass(Database::class)]
final class LifecycleTest extends IntegrationTestCase
{
    public function testTransactionsCommitAndRollBack(): void
    {
        $this->createPersonSchema();

        $this->connection->transaction(function (): void {
            $this->connection->run("CREATE (:Person {name: 'Committed', age: 1})");
        });

        $propagated = null;

        try {
            $this->connection->transaction(function (): never {
                $this->connection->run("CREATE (:Person {name: 'RolledBack', age: 1})");
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            $propagated = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $propagated, 'the exception should have propagated');
        self::assertSame('boom', $propagated->getMessage());

        $names = $this->connection->query('MATCH (p:Person) RETURN p.name')->fetchColumn();
        self::assertSame(['Committed'], $names);
    }

    public function testATransactionReturnsItsCallbackValue(): void
    {
        $this->createPersonSchema();

        $count = $this->connection->transaction(function (): mixed {
            $this->connection->run("CREATE (:Person {name: 'X', age: 1})");

            return $this->connection->query('MATCH (p:Person) RETURN count(*)')->fetchOne();
        });

        self::assertSame(1, $count);
    }

    public function testAClosedStatementIsNotServedFromTheCache(): void
    {
        $this->connection->prepare('RETURN $n')->close();

        self::assertSame(7, $this->connection->prepare('RETURN $n')->execute(['n' => 7])->fetchOne());
        self::assertSame(8, $this->connection->query('RETURN $n', ['n' => 8])->fetchOne());
    }

    public function testAnEvictedStatementStillWorksForItsHolder(): void
    {
        $held = $this->connection->prepare('RETURN $n');
        $result = $held->execute(['n' => 1]);
        for ($i = 0; $i < 64; ++$i) {
            $this->connection->prepare("RETURN {$i}");
        }

        self::assertSame(1, $result->fetchOne());
        self::assertSame(2, $held->execute(['n' => 2])->fetchOne());

        $this->connection->close();
        self::assertTrue($held->isClosed());
    }

    public function testSeveralConnectionsShareOneDatabase(): void
    {
        $this->createPersonSchema();
        $second = $this->database->connect();

        $this->connection->run("CREATE (:Person {name: 'Written', age: 1})");

        self::assertSame(1, $second->query('MATCH (p:Person) RETURN count(*)')->fetchOne());
    }

    public function testClosingIsIdempotent(): void
    {
        $this->database->close();
        $this->database->close();

        self::assertTrue($this->database->isClosed());
    }

    public function testDroppedAndClosedConnectionsDoNotStopTheDatabaseFromClosingTheLiveOnes(): void
    {
        $kept = [];
        for ($i = 0; $i < 30; ++$i) {
            $connection = $this->database->connect();
            if ($i % 3 === 1) {
                $connection->close();
            }
            if ($i % 3 === 2) {
                $kept[] = $connection;
            }
        }
        unset($connection);

        $this->database->close();

        foreach ($kept as $connection) {
            self::assertTrue($connection->isClosed());
        }
    }

    public function testClosingTheDatabaseClosesItsConnections(): void
    {
        $connection = $this->database->connect();
        $this->database->close();

        self::assertTrue($connection->isClosed());

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('This connection is closed.');
        $connection->query('RETURN 1');
    }

    public function testAnInMemoryDatabaseWorksWithoutAPath(): void
    {
        $memory = Database::inMemory(connector: self::connectorUnderTest());
        try {
            $connection = $memory->connect();
            $connection->run('CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
            $connection->run('CREATE (:T {id: 1})');

            self::assertSame(1, $connection->query('MATCH (t:T) RETURN count(*)')->fetchOne());
        } finally {
            $memory->close();
        }
    }

    public function testTwoInMemoryDatabasesAreIsolated(): void
    {
        $first = Database::inMemory(connector: self::connectorUnderTest());
        $second = Database::inMemory(connector: self::connectorUnderTest());

        try {
            $first->connect()->run('CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');

            $tables = $second->connect()->query('CALL show_tables() RETURN name')->fetchColumn();
            self::assertNotContains('T', $tables);
        } finally {
            $first->close();
            $second->close();
        }
    }

    public function testConnectionSettingsAreAccepted(): void
    {
        $this->connection->setMaxThreads(2)->setQueryTimeout(30_000);

        self::assertSame(1, $this->connection->query('RETURN 1 AS ok')->fetchOne());
    }

    #[TestWith(['setMaxThreads', 'The thread count cannot be negative, got -1.'])]
    #[TestWith(['setQueryTimeout', 'The query timeout cannot be negative, got -1.'])]
    public function testANegativeConnectionSettingIsRefused(string $setter, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->connection->{$setter}(-1);
    }

    public function testConfigIsAppliedWhenOpening(): void
    {
        $this->database->close();

        $configured = new Database(
            $this->databasePath(),
            new Config(bufferPoolSize: 64 * 1024 * 1024, maxThreads: 2, compression: true),
            self::connectorUnderTest(),
        );

        try {
            self::assertSame(1, $configured->connect()->query('RETURN 1 AS ok')->fetchOne());
        } finally {
            $configured->close();
        }
    }

    public function testTheConnectorIdentifiesItself(): void
    {
        self::assertContains($this->database->connectorId(), ['ext', 'ffi']);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', $this->database->libraryVersion());
    }

    /**
     * Results are read lazily, so a result must not outlive the connection that produced
     * it without saying so clearly instead of crashing.
     */
    public function testAResultIsUnusableOnceItsConnectionIsGone(): void
    {
        $result = $this->connection->query('RETURN 1 AS a');
        $this->connection->close();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('This result handle is unusable: its connection was closed.');
        $result->fetchOne();
    }

    public function testAStreamingStatementResultIsUnusableOnceItsConnectionIsGone(): void
    {
        $result = $this->connection->prepare('UNWIND [$n, $n] AS a RETURN a')->execute(['n' => 1]);
        self::assertSame(1, $result->fetchOne());
        $this->connection->close();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('This result handle is unusable: its connection was closed.');
        $result->fetchOne();
    }

    /** Frees the C objects after their parents are gone, which must neither throw nor crash. */
    public function testChildrenCanBeClosedAfterTheDatabase(): void
    {
        $result = $this->connection->query('UNWIND range(1, 10000) AS i RETURN i');
        $chain = $this->connection->queryMultiple('RETURN 1; RETURN 2');
        $statement = $this->connection->prepare('RETURN $n');
        $streaming = $statement->execute(['n' => 1]);
        self::assertSame(1, $result->fetchOne());

        $this->database->close();

        $result->close();
        foreach ($chain as $link) {
            $link->close();
        }
        $streaming->close();
        $statement->close();

        $reopened = $this->reopen();
        self::assertSame(1, $reopened->connect()->query('RETURN 1')->fetchOne());
        $reopened->close();
    }

    /** @return iterable<string, array{string, class-string<\Throwable>, string}> */
    public static function handlesAfterTheirDatabase(): iterable
    {
        $reason = 'handle is unusable: the database it belongs to was closed.';

        yield 'connection' => ['query', ConnectorException::class, "This connection {$reason}"];
        yield 'result' => ['fetch', ConnectionException::class, "This result {$reason}"];
        yield 'statement' => ['execute', ConnectionException::class, "This statement {$reason}"];
        yield 'result of a closed connection' => [
            'fetch after closeConnection',
            ConnectionException::class,
            'This result handle is unusable: its connection was closed.',
        ];
    }

    /**
     * Database::close() closes connections first, so only the connector can reach this.
     *
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('handlesAfterTheirDatabase')]
    public function testAHandleNamesWhatWasClosed(string $use, string $exception, string $message): void
    {
        $connector = $this->database->connector();
        $database = $this->openRawDatabase($connector);
        $connection = $connector->connect($database);
        $result = $connector->query($connection, 'RETURN 1');
        $statement = $connector->prepare($connection, 'RETURN 1');
        // A statement is checked after the connection it runs on, so that one must stay open.
        $other = $connector->connect($this->openRawDatabase($connector));

        if ($use === 'fetch after closeConnection') {
            $connector->closeConnection($connection);
        }
        $connector->closeDatabase($database);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        match ($use) {
            'query' => $connector->query($connection, 'RETURN 1'),
            'execute' => $connector->execute($other, $statement),
            default => $connector->fetch($result),
        };
    }

    /**
     * A statement without rows, such as BEGIN, leaves a result that liblbug cannot destroy once
     * the database is gone. A child process, because the failure is a segmentation fault.
     */
    #[TestWith(['$result->close(); echo "ok";'])]
    #[TestWith(['echo "ok"; exit;'])]
    public function testATransactionResultOutlivesAClosedDatabase(string $then): void
    {
        $connector = self::connectorUnderTest();
        $root = \dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . ('$database = ' . Database::class . '::inMemory(new Ladybug\Config(connector: "' . $connector->id() . '"));')
            . '$result = $database->connect()->query("BEGIN TRANSACTION");'
            . '$database->close();'
            . $then;
        // The extension under test is either the one built here or one that php.ini loads.
        $built = $root . '/ext/modules/ladybug.so';
        $load = $connector instanceof ExtConnector && is_file($built) ? ['-d', "extension={$built}"] : [];

        $process = proc_open([PHP_BINARY, ...$load, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process));
        self::assertSame('ok', $output);
    }

    /** The public API closes statements first, so only the connector can reach this. */
    public function testAStatementHandleIsUnusableOnceItsConnectionIsGone(): void
    {
        $connector = $this->database->connector();
        $database = $this->openRawDatabase($connector);
        $connection = $connector->connect($database);
        $statement = $connector->prepare($connection, 'RETURN 1');
        $connector->closeConnection($connection);
        $other = $connector->connect($database);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('This statement handle is unusable: its connection was closed.');
        $connector->execute($other, $statement);
    }

    public function testAResultIsUnusableOnceItsDatabaseIsClosed(): void
    {
        $result = $this->connection->query('UNWIND [1, 2] AS a RETURN a');
        self::assertSame(1, $result->fetchOne());
        $this->database->close();

        $this->expectException(ConnectionException::class);
        $result->fetchOne();
    }

    /** The public API ignores a second close, so only the connector can reach this. */
    public function testASecondCloseOfADatabaseHandleDoesNothing(): void
    {
        $connector = $this->database->connector();
        $database = $this->openRawDatabase($connector);

        $connector->closeDatabase($database);
        $connector->closeDatabase($database);

        self::assertFalse($database->isOpen());
    }

    /** @return iterable<string, array{string, array<string, int>}> */
    public static function executeAfterAClose(): iterable
    {
        foreach (['closeConnection', 'closeDatabase', 'closeStatement'] as $close) {
            yield "{$close}, no parameters" => [$close, []];
            yield "{$close}, a parameter" => [$close, ['n' => 1]];
        }
    }

    /** @param array<string, int> $parameters */
    #[DataProvider('executeAfterAClose')]
    public function testExecuteAfterACloseThrowsAConnectorException(string $close, array $parameters): void
    {
        $connector = $this->database->connector();
        $database = $this->openRawDatabase($connector);
        $connection = $connector->connect($database);
        $statement = $connector->prepare($connection, $parameters === [] ? 'RETURN 1' : 'RETURN $n');
        $connector->{$close}(match ($close) {
            'closeConnection' => $connection,
            'closeDatabase' => $database,
            default => $statement,
        });

        $this->expectException(ConnectorException::class);
        $connector->execute($connection, $statement, $parameters);
    }

    /**
     * PreparedStatement converts a Stringable first, so only the connector can reach this.
     *
     * @param class-string<\Throwable> $exception
     */
    #[TestWith(['closeConnection', ConnectionException::class])]
    #[TestWith(['closeDatabase', ConnectionException::class])]
    #[TestWith(['closeStatement', ConnectorException::class])]
    public function testAStringableParameterThatClosesAHandle(string $close, string $exception): void
    {
        $connector = $this->database->connector();
        $database = $this->openRawDatabase($connector);
        $connection = $connector->connect($database);
        $statement = $connector->prepare($connection, 'RETURN $n');
        $value = new class (static fn() => $connector->{$close}(match ($close) {
            'closeConnection' => $connection,
            'closeDatabase' => $database,
            default => $statement,
        })) implements \Stringable {
            public function __construct(private readonly \Closure $close) {}

            public function __toString(): string
            {
                ($this->close)();

                return 'x';
            }
        };

        $this->expectException($exception);
        $connector->execute($connection, $statement, ['n' => $value]);
    }

    #[TestWith(['closeResult', 'fetch'])]
    #[TestWith(['closeResult', 'columnNames'])]
    #[TestWith(['closeStatement', 'execute'])]
    public function testAHandleClosedAfterItsConnectionIsClosedItself(string $close, string $use): void
    {
        $connector = $this->database->connector();
        $database = $this->openRawDatabase($connector);
        $connection = $connector->connect($database);
        $handle = $close === 'closeResult'
            ? $connector->query($connection, 'RETURN 1')
            : $connector->prepare($connection, 'RETURN 1');
        $other = $connector->connect($database);
        $connector->closeConnection($connection);
        $connector->{$close}($handle);

        $this->expectException(ConnectorException::class);
        $use === 'execute' ? $connector->execute($other, $handle) : $connector->{$use}($handle);
    }

    /** The statement belongs to another connection than the one that runs it. */
    #[TestWith(['n'])]
    #[TestWith(['undeclared'])]
    public function testAStringableParameterThatClosesTheRunningConnection(string $name): void
    {
        $connector = $this->database->connector();
        $database = $this->openRawDatabase($connector);
        $owner = $connector->connect($database);
        $running = $connector->connect($database);
        $statement = $connector->prepare($owner, 'RETURN $n');
        $value = new class (static fn() => $connector->closeConnection($running)) implements \Stringable {
            public function __construct(private readonly \Closure $close) {}

            public function __toString(): string
            {
                ($this->close)();

                return 'x';
            }
        };

        try {
            $connector->execute($running, $statement, [$name => $value]);
            self::fail('A closed connection should not execute');
        } catch (\Throwable $e) {
            self::assertSame(ConnectorException::class, $e::class);
        }

        // Nothing was bound: the statement still misses its parameter.
        $this->expectException(QueryException::class);
        $connector->execute($owner, $statement);
    }

    public function testExtFetchRejectsClosedForeignAndWrongHandles(): void
    {
        $connector = $this->database->connector();
        if (!$connector instanceof ExtConnector) {
            self::markTestSkipped('These are the messages of the extension connector.');
        }

        $database = $this->openRawDatabase($connector);
        $connection = $connector->connect($database);
        $result = $connector->query($connection, 'RETURN 1');
        self::assertInstanceOf(ExtHandle::class, $result);
        self::assertNotNull($result->result);
        $connector->closeResult($result);
        self::assertNull($result->result);

        $cases = [
            [$result, 'This result handle is already closed.'],
            [$connection, 'Expected a result handle, got a connection handle.'],
            [new FakeHandle('result'), \sprintf(
                'Handle mismatch: the native connector received a %s. Handles cannot be shared between connectors.',
                FakeHandle::class,
            )],
            [new ExtHandle('result', new \stdClass()), \sprintf(
                'ext-ladybug returned a stdClass where a %s was expected; the extension does not match ABI version %d.',
                Result::class,
                ExtConnector::ABI_VERSION,
            )],
        ];
        foreach ($cases as [$handle, $message]) {
            try {
                $connector->fetch($handle);
                self::fail("Expected: {$message}");
            } catch (ConnectorException $e) {
                self::assertSame(ConnectorException::class, $e::class);
                self::assertSame($message, $e->getMessage());
            }
        }
    }
}
