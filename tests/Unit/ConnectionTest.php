<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\Connection;
use Ladybug\Connector\Handle;
use Ladybug\Database;
use Ladybug\Exception\ConnectionException;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\QueryException;
use Ladybug\Tests\Fake\FakeConnector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Checks the decisions Connection makes on its own — direct query versus prepare, the
 * statement cache, transaction bracketing — without involving a real database.
 */
#[CoversClass(Connection::class)]
#[CoversClass(Database::class)]
final class ConnectionTest extends TestCase
{
    private FakeConnector $connector;

    private Database $database;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connector = new FakeConnector();
        $this->database = new Database('/tmp/fake.lbdb', connector: $this->connector);
        $this->connection = $this->database->connect();
    }

    public function testEveryCopyReadsTheColumnsOnceBeforeCopying(): void
    {
        $this->connector->willReturn([['s', 'STRING', true]], ['name', 'type', 'primary key']);

        $this->connection->copyInto('T', [['a'], ['']]);
        $this->connection->copyInto('T', [['b']]);

        $queries = array_values(preg_grep('/^query\(/', $this->connector->calls) ?: []);
        self::assertCount(4, $queries);
        self::assertSame("query(CALL table_info('T') RETURN *)", $queries[0]);
        self::assertStringStartsWith('query(COPY `T` FROM', $queries[1]);
        self::assertSame($queries[0], $queries[2]);
    }

    public function testACopyClosesItsResultBeforeItReturns(): void
    {
        // The destructor would close the result too; only the stack tells the two apart.
        $connector = new class extends FakeConnector {
            public ?Handle $copy = null;

            public bool $closedByDestructor = false;

            public function query(Handle $connection, string $cypher): Handle
            {
                $result = parent::query($connection, $cypher);

                return str_starts_with($cypher, 'COPY ') ? $this->copy = $result : $result;
            }

            public function closeResult(Handle $result): void
            {
                if ($result === $this->copy) {
                    $this->closedByDestructor = \in_array('__destruct', array_column(debug_backtrace(), 'function'), true);
                }
                parent::closeResult($result);
            }
        };
        $connector->willReturn([['s', 'STRING', true]], ['name', 'type', 'primary key']);
        $database = new Database(':memory:', connector: $connector);

        $database->connect()->copyInto('T', [['a']]);

        self::assertContains($connector->copy, $connector->closedResults);
        self::assertFalse($connector->closedByDestructor);
        $database->close();
    }

    public function testACopyOfNothingRunsNoQuery(): void
    {
        $this->connection->copyInto('T', [], ['a']);

        self::assertSame([], preg_grep('/^query\(/', $this->connector->calls));
    }

    public function testDroppedConnectionsLeaveNothingOnTheDatabase(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $this->database->connect();
            $this->database->connect()->close();
        }

        $connections = (new \ReflectionProperty(Database::class, 'connections'))->getValue($this->database);

        // The one from setUp() is the only one still alive.
        self::assertInstanceOf(\WeakMap::class, $connections);
        self::assertCount(1, $connections);
    }

    public function testClosingTheDatabaseClosesLiveConnectionsInTheOrderTheyWereMade(): void
    {
        $connector = new class extends FakeConnector {
            /** @var list<Handle> */
            public array $opened = [];

            /** @var list<int> */
            public array $closed = [];

            public ?\Closure $onClose = null;

            public function connect(Handle $database): Handle
            {
                return $this->opened[] = parent::connect($database);
            }

            public function closeConnection(Handle $connection): void
            {
                parent::closeConnection($connection);
                $this->closed[] = (int) array_search($connection, $this->opened, true);
                $onClose = $this->onClose;
                $this->onClose = null;
                $onClose?->__invoke();
            }
        };
        $database = Database::inMemory(connector: $connector);
        $live = [$database->connect(), $database->connect(), $database->connect(), $database->connect()];
        unset($live[1]);
        // While the first one closes, the third loses its last reference: its destructor closes it.
        $connector->onClose = static function () use (&$live): void {
            unset($live[2]);
        };

        $database->close();

        self::assertSame([1, 0, 2, 3], $connector->closed);
        self::assertSame('closeDatabase', $connector->calls[\count($connector->calls) - 1]);
    }

    public function testANestedTransactionSendsNoQuery(): void
    {
        $this->connection->transaction(static function (Connection $c): void {
            try {
                $c->transaction(static fn(): null => null);
                self::fail('the nested call must throw');
            } catch (QueryException) {
            }
        });

        self::assertSame(
            ['query(BEGIN TRANSACTION)', 'query(COMMIT)'],
            array_values(preg_grep('/^query\(/', $this->connector->calls) ?: []),
        );
    }

    public function testAFailedCommitIsRolledBackAndRethrown(): void
    {
        $connector = new class extends FakeConnector {
            public function query(Handle $connection, string $cypher): Handle
            {
                $result = parent::query($connection, $cypher);
                if ($cypher === 'COMMIT') {
                    throw new QueryException('commit failed', $cypher);
                }

                return $result;
            }
        };
        $connection = (new Database(':memory:', connector: $connector))->connect();

        try {
            $connection->transaction(static fn(): null => null);
            self::fail('transaction() must throw');
        } catch (QueryException $e) {
            self::assertSame('commit failed', $e->getMessage());
        }

        self::assertSame(
            ['query(BEGIN TRANSACTION)', 'query(COMMIT)', 'query(ROLLBACK)'],
            array_values(preg_grep('/^query\(/', $connector->calls) ?: []),
        );
    }

    public function testAQueryWithoutParametersSkipsPreparation(): void
    {
        $this->connection->query('RETURN 1');

        self::assertContains('query(RETURN 1)', $this->connector->calls);
        self::assertNotContains('prepare(RETURN 1)', $this->connector->calls);
    }

    public function testAQueryWithParametersIsPreparedAndExecuted(): void
    {
        $this->connection->query('RETURN $n', ['n' => 1]);

        self::assertContains('prepare(RETURN $n)', $this->connector->calls);
        self::assertContains('execute({"n":1})', $this->connector->calls);
    }

    public function testPreparedStatementsAreCachedByCypherText(): void
    {
        $first = $this->connection->prepare('RETURN $n');
        $second = $this->connection->prepare('RETURN $n');

        self::assertSame($first, $second);
        self::assertSame(1, array_count_values($this->connector->calls)['prepare(RETURN $n)']);
    }

    public function testTheStatementCacheEvictsTheLeastRecentlyUsed(): void
    {
        // 64 is the cache size; the 65th entry must evict the oldest one.
        for ($i = 0; $i < 65; ++$i) {
            $this->connection->prepare("RETURN {$i}");
        }

        self::assertContains('closeStatement', $this->connector->calls, 'an evicted statement is freed');
    }

    public function testAStatementTheCallerClosedIsPreparedAgain(): void
    {
        $closed = $this->connection->prepare('RETURN $n');
        $closed->close();

        $fresh = $this->connection->prepare('RETURN $n');

        self::assertNotSame($closed, $fresh);
        self::assertFalse($fresh->isClosed());
        self::assertSame(2, array_count_values($this->connector->calls)['prepare(RETURN $n)']);

        $this->connection->query('RETURN $n', ['n' => 1]);
        self::assertContains('execute({"n":1})', $this->connector->calls);
    }

    public function testEvictionDoesNotCloseAStatementTheCallerStillHolds(): void
    {
        $held = $this->connection->prepare('RETURN $n');
        for ($i = 0; $i < 64; ++$i) {
            $this->connection->prepare("RETURN {$i}");
        }

        self::assertFalse($held->isClosed());
        self::assertNotContains('closeStatement', $this->connector->calls);

        $held->execute(['n' => 1]);
        self::assertContains('execute({"n":1})', $this->connector->calls);

        // It left the cache, so the same Cypher text is prepared again.
        self::assertNotSame($held, $this->connection->prepare('RETURN $n'));
    }

    public function testClosingTheConnectionClosesAnEvictedStatementTheCallerStillHolds(): void
    {
        $held = $this->connection->prepare('RETURN $n');
        for ($i = 0; $i < 64; ++$i) {
            $this->connection->prepare("RETURN {$i}");
        }

        $this->connection->close();

        self::assertTrue($held->isClosed());
        $calls = $this->connector->calls;
        self::assertLessThan(
            array_search('closeConnection', $calls, true),
            array_search('closeStatement', $calls, true),
            'statements are freed before their connection',
        );
    }

    public function testRunReturnsTheRowCountAndReleasesTheResult(): void
    {
        $this->connector->rows = [[1], [2], [3]];

        self::assertSame(3, $this->connection->run('MATCH (n) RETURN n'));
        self::assertContains('closeResult', $this->connector->calls);
    }

    public function testTransactionCommitsOnSuccess(): void
    {
        $outcome = $this->connection->transaction(static fn(Connection $conn): string => 'done');

        self::assertSame('done', $outcome);
        self::assertContains('query(BEGIN TRANSACTION)', $this->connector->calls);
        self::assertContains('query(COMMIT)', $this->connector->calls);
        self::assertNotContains('query(ROLLBACK)', $this->connector->calls);
    }

    public function testTransactionRollsBackAndRethrows(): void
    {
        $propagated = null;

        try {
            $this->connection->transaction(static function (): never {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            $propagated = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $propagated, 'the exception should have propagated');
        self::assertSame('boom', $propagated->getMessage());

        self::assertContains('query(ROLLBACK)', $this->connector->calls);
        self::assertNotContains('query(COMMIT)', $this->connector->calls);
    }

    public function testAReadOnlyTransactionUsesTheReadOnlyForm(): void
    {
        $this->connection->transaction(static fn(): null => null, readOnly: true);

        self::assertContains('query(BEGIN TRANSACTION READ ONLY)', $this->connector->calls);
    }

    public function testConnectionSettingsAreForwarded(): void
    {
        $this->connection->setMaxThreads(4)->setQueryTimeout(1500);
        $this->connection->interrupt();

        self::assertContains('setMaxThreads(4)', $this->connector->calls);
        self::assertContains('setQueryTimeout(1500)', $this->connector->calls);
        self::assertContains('interrupt', $this->connector->calls);
    }

    #[TestWith(['setMaxThreads', 'The thread count cannot be negative, got -1.'])]
    #[TestWith(['setQueryTimeout', 'The query timeout cannot be negative, got -1.'])]
    public function testANegativeSettingIsRefusedBeforeItReachesTheConnector(string $setter, string $message): void
    {
        try {
            $this->connection->{$setter}(-1);
            self::fail('a negative value should not be accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertNotContains("{$setter}(-1)", $this->connector->calls);
    }

    public function testZeroIsAValidSetting(): void
    {
        $this->connection->setMaxThreads(0)->setQueryTimeout(0);

        self::assertContains('setMaxThreads(0)', $this->connector->calls);
        self::assertContains('setQueryTimeout(0)', $this->connector->calls);
    }

    public function testClosingTheDatabaseClosesItsConnections(): void
    {
        $this->database->close();

        self::assertTrue($this->connection->isClosed());
        self::assertTrue($this->database->isClosed());
    }

    public function testAClosedConnectionRefusesQueries(): void
    {
        $this->connection->close();

        $this->expectException(ConnectionException::class);
        $this->connection->query('RETURN 1');
    }

    public function testTheConnectorIdAndVersionAreExposed(): void
    {
        self::assertSame('fake', $this->database->connectorId());
        self::assertSame('0.0.0-fake', $this->database->libraryVersion());
    }
}
