<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Connection;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;
use Ladybug\PreparedStatement;
use Ladybug\QueryResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** A query error inside transaction() must not leave a part of the work behind (#224). */
final class TransactionFailureTest extends IntegrationTestCase
{
    private const REFUSAL = 'This transaction failed. Nothing else can run on this connection until transaction() ends.';

    private const DUPLICATE = 'CREATE (:T {id: 1})';

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->run('CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
    }

    /** @return iterable<string, array{\Closure(Connection): mixed}> */
    public static function failures(): iterable
    {
        $binder = 'MATCH (x:Nope) RETURN x';

        yield 'runtime, direct' => [static fn(Connection $c): int => $c->run(self::DUPLICATE)];
        yield 'runtime, query()' => [static fn(Connection $c): QueryResult => $c->query(self::DUPLICATE)];
        yield 'runtime, parameters' => [static fn(Connection $c): int => $c->run('CREATE (:T {id: $id})', ['id' => 1])];
        yield 'runtime, prepared' => [static fn(Connection $c): QueryResult => $c->prepare(self::DUPLICATE)->execute()];
        yield 'runtime, queryMultiple()' => [static fn(Connection $c): array => $c->queryMultiple('RETURN 1; ' . self::DUPLICATE)];
        yield 'runtime, later statement of run()' => [static fn(Connection $c): int => $c->run('RETURN 1; ' . self::DUPLICATE)];
        yield 'runtime, later statement of query()' => [static fn(Connection $c): QueryResult => $c->query('RETURN 1; RETURN 2; ' . self::DUPLICATE)];
        yield 'runtime, copyInto()' => [static fn(Connection $c): int => $c->copyInto('T', [[7], [7]])];
        yield 'binder, direct' => [static fn(Connection $c): int => $c->run($binder)];
        yield 'binder, prepare()' => [static fn(Connection $c): PreparedStatement => $c->prepare($binder)];
        yield 'parser, direct' => [static fn(Connection $c): int => $c->run('NOPE')];
        yield 'parser, prepare()' => [static fn(Connection $c): PreparedStatement => $c->prepare('NOPE')];
    }

    /** @param \Closure(Connection): mixed $fail */
    #[DataProvider('failures')]
    public function testACaughtErrorFailsTheWholeTransaction(\Closure $fail): void
    {
        $statement = $this->connection->prepare('CREATE (:T {id: $id})');
        $original = null;
        $refused = [];

        $thrown = $this->transactionError(function (Connection $c) use ($fail, $statement, &$original, &$refused): string {
            $c->run(self::DUPLICATE);
            try {
                $fail($c);
            } catch (QueryException $e) {
                $original = $e;
            }

            foreach ([
                static fn(): QueryResult => $c->query('CREATE (:T {id: 2})'),
                static fn(): int => $c->run('CREATE (:T {id: $id})', ['id' => 3]),
                static fn(): array => $c->queryMultiple('CREATE (:T {id: 4})'),
                static fn(): QueryResult => $statement->execute(['id' => 5]),
                static fn(): int => $c->copyInto('T', [[6]]),
                static fn(): int => $c->run('COMMIT'),
            ] as $later) {
                try {
                    $later();
                } catch (QueryException $e) {
                    $refused[] = [$e->getMessage(), $e->getPrevious()];
                }
            }

            return 'returned normally';
        });

        self::assertNotNull($original);
        self::assertSame(self::REFUSAL, $thrown->getMessage());
        self::assertSame($original, $thrown->getPrevious());
        self::assertSame(array_fill(0, 6, [self::REFUSAL, $original]), $refused);
        self::assertSame([], $this->ids());
        $this->assertTheConnectionWorks();
    }

    public function testAnUncaughtErrorIsRethrownAsItIs(): void
    {
        $original = null;

        $thrown = $this->transactionError(function (Connection $c) use (&$original): void {
            $c->run(self::DUPLICATE);
            try {
                $c->run(self::DUPLICATE);
            } catch (QueryException $e) {
                throw $original = $e;
            }
        });

        self::assertSame($original, $thrown);
        self::assertSame([], $this->ids());
        $this->assertTheConnectionWorks();
    }

    #[TestWith(['query'])]
    #[TestWith(['run'])]
    public function testARefusalKeepsTheParametersAsTheyWereSent(string $method): void
    {
        $refused = null;
        $value = 'sent';

        $this->transactionError(static function (Connection $c) use ($method, &$value, &$refused): void {
            try {
                $c->query('RETURN nothing');
            } catch (QueryException) {
            }

            try {
                $c->{$method}('RETURN $v', ['v' => &$value]);
            } catch (QueryException $e) {
                $refused = $e;
            }
        });
        $value = 'changed';

        self::assertSame(['v' => 'sent'], $refused?->parameters);
    }

    public function testASecondFailedTransactionReportsItsOwnError(): void
    {
        foreach (['Nope', 'Missing'] as $table) {
            $thrown = $this->transactionError(static function (Connection $c) use ($table): void {
                try {
                    $c->run("MATCH (x:{$table}) RETURN x");
                } catch (QueryException) {
                }
            });

            self::assertStringContainsString($table, (string) $thrown->getPrevious()?->getMessage());
        }

        $this->assertTheConnectionWorks();
    }

    public function testAnErrorThatPhpRaisesBeforeLiblbugRunsDoesNotFailTheTransaction(): void
    {
        $this->connection->transaction(static function (Connection $c): void {
            $result = $c->query('RETURN 1');
            $result->close();
            foreach ([
                static fn(): int => $c->run('RETURN $v', ['v' => "a\0"]),
                static fn(): int => $c->run("RETURN 1\0"),
                static fn(): int => $c->copyInto('no`table', [[1]]),
                $result->count(...),
                static fn(): array => $c->query('RETURN 1')->fetchColumn('nope'),
            ] as $call) {
                try {
                    $call();
                    self::fail('the call must throw');
                } catch (TypeException|InvalidArgumentException|QueryException) {
                }
            }

            $c->run(self::DUPLICATE);
        });

        self::assertSame([1], $this->ids());
    }

    public function testAnErrorOfAnotherConnectionDoesNotFailTheTransaction(): void
    {
        $other = $this->database->connect();

        $this->connection->transaction(static function (Connection $c) use ($other): void {
            try {
                $other->run('MATCH (x:Nope) RETURN x');
            } catch (QueryException) {
            }

            $c->run(self::DUPLICATE);
        });

        self::assertSame([1], $this->ids());
    }

    public function testEveryResultSetOfQueryIsStillReachableInsideATransaction(): void
    {
        $values = $this->connection->transaction(static function (Connection $c): array {
            $values = [];
            $result = $c->query('RETURN 1; RETURN 2; RETURN 3');
            do {
                $values[] = $result->fetchOne();
            } while (($result = $result->nextResultSet()) instanceof QueryResult);

            // Sets that the caller does not read are released with the first one.
            $c->run('RETURN 1; RETURN 2');

            return $values;
        });

        self::assertSame([1, 2, 3], $values);
    }

    #[TestWith([null])]
    #[TestWith(['MATCH (x:Nope) RETURN x'])]
    #[TestWith(['NOPE'])]
    public function testAnAbandonedFiberRollsBackAndFreesTheConnection(?string $failing): void
    {
        $fiber = new \Fiber(function () use ($failing): void {
            $this->connection->transaction(static function (Connection $c) use ($failing): void {
                $c->run(self::DUPLICATE);
                if ($failing !== null) {
                    try {
                        $c->run($failing);
                    } catch (QueryException) {
                    }
                }

                \Fiber::suspend();
            });
        });
        $fiber->start();

        unset($fiber);

        self::assertSame([], $this->ids());
        $this->assertTheConnectionWorks();
    }

    public function testExitInTheCallbackLeavesNoWork(): void
    {
        $connector = self::connectorUnderTest()->id();
        $this->database->close();
        $root = \dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . '$database = new Ladybug\Database(' . var_export($this->databasePath(), true) . ', '
            . 'new Ladybug\Config(connector: ' . var_export($connector, true) . '));'
            . '$database->connect()->transaction(static function (Ladybug\Connection $c): never {'
            . '$c->run("' . self::DUPLICATE . '"); echo "written"; exit; });';
        // The extension under test is either the one built here or one that php.ini loads.
        $built = $root . '/ext/modules/ladybug.so';
        $load = $connector === 'ext' && is_file($built) ? ['-d', "extension={$built}"] : [];

        $process = proc_open([\PHP_BINARY, ...$load, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process));
        self::assertSame('written', $output);
        $this->database = $this->reopen();
        $this->connection = $this->database->connect();
        self::assertSame([], $this->ids());
    }

    /** @param callable(Connection): mixed $work */
    private function transactionError(callable $work): QueryException
    {
        try {
            $this->connection->transaction($work);
        } catch (QueryException $e) {
            return $e;
        }

        self::fail('transaction() must throw');
    }

    /** @return list<mixed> */
    private function ids(): array
    {
        return $this->connection->query('MATCH (t:T) RETURN t.id ORDER BY t.id')->fetchColumn();
    }

    private function assertTheConnectionWorks(): void
    {
        $this->connection->transaction(static fn(Connection $c): int => $c->run('CREATE (:T {id: 100})'));
        self::assertSame([100], $this->ids());
        $this->connection->run('MATCH (t:T) DELETE t');
    }
}
