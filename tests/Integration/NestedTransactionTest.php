<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Connection;
use Ladybug\Exception\QueryException;
use PHPUnit\Framework\Attributes\TestWith;

/** A connection has one transaction, so a second transaction() on it is refused (#71). */
final class NestedTransactionTest extends IntegrationTestCase
{
    private const NESTED = 'Nested transaction() calls are not supported on one connection.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->run('CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testACaughtNestedCallKeepsTheOuterTransaction(bool $readOnly): void
    {
        $this->connection->transaction(static function (Connection $c) use ($readOnly): void {
            $c->run('CREATE (:T {id: 1})');
            try {
                $c->transaction(self::mustNotRun(), $readOnly);
                self::fail('the nested call must throw');
            } catch (QueryException $e) {
                self::assertSame(self::NESTED, $e->getMessage());
            }

            $c->run('CREATE (:T {id: 2})');
        });

        self::assertSame([1, 2], $this->ids());
        $this->assertTransactionWorks();
    }

    public function testAnUncaughtNestedCallRollsBackTheOuterTransaction(): void
    {
        try {
            $this->connection->transaction(static function (Connection $c): void {
                $c->run('CREATE (:T {id: 1})');
                $c->transaction(static fn(): null => null);
            });
            self::fail('transaction() must throw');
        } catch (QueryException $e) {
            self::assertSame(self::NESTED, $e->getMessage());
        }

        self::assertSame([], $this->ids());
        $this->assertTransactionWorks();
    }

    public function testANestedCallAfterAFailedQueryReportsTheQueryError(): void
    {
        $original = null;

        try {
            $this->connection->transaction(static function (Connection $c) use (&$original): void {
                $c->run('CREATE (:T {id: 1})');
                try {
                    $c->run('CREATE (:T {id: 1})');
                } catch (QueryException $e) {
                    $original = $e;
                }

                $c->transaction(self::mustNotRun());
            });
            self::fail('transaction() must throw');
        } catch (QueryException $e) {
            self::assertStringStartsWith('This transaction failed.', $e->getMessage());
            self::assertNotNull($original);
            self::assertSame($original, $e->getPrevious());
        }

        self::assertSame([], $this->ids());
        $this->assertTransactionWorks();
    }

    public function testATransactionOfAnotherConnectionIsIndependent(): void
    {
        $other = $this->database->connect();

        try {
            $this->connection->transaction(static function (Connection $c) use ($other): never {
                $c->run('CREATE (:T {id: 1})');
                $other->transaction(static fn(Connection $o): int => $o->run('CREATE (:T {id: 2})'));

                throw new \RuntimeException('outer');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('outer', $e->getMessage());
        }

        self::assertSame([2], $this->ids());
        $this->assertTransactionWorks();
    }

    public function testAfterAManualBeginLiblbugRefusesAndRollsBack(): void
    {
        $this->connection->run('BEGIN TRANSACTION');
        $this->connection->run('CREATE (:T {id: 1})');

        try {
            $this->connection->transaction(self::mustNotRun());
            self::fail('transaction() must throw');
        } catch (QueryException $e) {
            self::assertStringContainsString('already has an active transaction', $e->getMessage());
        }

        self::assertSame([], $this->ids());
        $this->assertTransactionWorks();
    }

    public function testASuspendedFiberKeepsItsTransaction(): void
    {
        $fiber = new \Fiber(function (): void {
            $this->connection->transaction(static function (Connection $c): void {
                $c->run('CREATE (:T {id: 1})');
                \Fiber::suspend();
                $c->run('CREATE (:T {id: 2})');
            });
        });
        $fiber->start();

        try {
            $this->connection->transaction(self::mustNotRun());
            self::fail('transaction() must throw');
        } catch (QueryException $e) {
            self::assertSame(self::NESTED, $e->getMessage());
        }

        $fiber->resume();

        self::assertSame([1, 2], $this->ids());
        $this->assertTransactionWorks();
    }

    /** @return \Closure(): null */
    private static function mustNotRun(): \Closure
    {
        return static fn(): never => self::fail('the callback must not run');
    }

    /** @return list<mixed> */
    private function ids(): array
    {
        return $this->connection->query('MATCH (t:T) RETURN t.id ORDER BY t.id')->fetchColumn();
    }

    private function assertTransactionWorks(): void
    {
        $this->connection->transaction(static fn(Connection $c): int => $c->run('CREATE (:T {id: 100})'));
        self::assertContains(100, $this->ids());
    }
}
