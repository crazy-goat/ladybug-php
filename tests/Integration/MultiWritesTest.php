<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Config;
use Ladybug\Connection;
use Ladybug\Database;
use Ladybug\Exception\QueryException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;

#[CoversNothing]
final class MultiWritesTest extends IntegrationTestCase
{
    private const REFUSAL = 'Only one write transaction at a time';

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWithoutMultiWritesASecondWriterIsRefused(bool $useCopy): void
    {
        $this->connection->run('CREATE NODE TABLE T(id INT64 PRIMARY KEY, who STRING)');
        $this->database->close();

        // Twice: the setting belongs to the open, not to the file.
        foreach ([1, 2] as $id) {
            $this->database = $this->reopen(new Config(enableMultiWrites: false));
            $first = $this->database->connect();
            $second = $this->database->connect();

            $first->run('BEGIN TRANSACTION');
            $this->write($first, $id, 'first', $useCopy);

            try {
                $this->write($second, $id, 'second', $useCopy);
                self::fail('A second write transaction should be refused.');
            } catch (QueryException $e) {
                self::assertStringContainsString(self::REFUSAL, $e->getMessage());
            }

            $first->run('COMMIT');

            self::assertSame(
                [['who' => 'first']],
                iterator_to_array($second->query('MATCH (t:T {id: $id}) RETURN t.who AS who', ['id' => $id])),
            );
            $this->database->close();
        }
    }

    /** Null and true leave the outcome of overlapping writers to liblbug, so only the open is checked. */
    #[TestWith([null])]
    #[TestWith([true])]
    public function testTheOtherValuesOpenADatabaseThatWrites(?bool $enableMultiWrites): void
    {
        $database = Database::inMemory(new Config(enableMultiWrites: $enableMultiWrites), self::connectorUnderTest());
        $connection = $database->connect();
        $connection->run('CREATE NODE TABLE T(id INT64 PRIMARY KEY)');

        self::assertSame(1, $connection->query('CREATE (t:T {id: 1}) RETURN t.id')->fetchOne());

        $database->close();
    }

    private function write(Connection $connection, int $id, string $who, bool $useCopy): void
    {
        if ($useCopy) {
            $connection->copyInto('T', [['id' => $id, 'who' => $who]]);

            return;
        }

        $connection->run('CREATE (:T {id: $id, who: $who})', ['id' => $id, 'who' => $who]);
    }
}
