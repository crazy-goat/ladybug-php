<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/** A clone would share the native handle and close it for the original. */
final class CloneTest extends IntegrationTestCase
{
    /** @return iterable<string, array{string}> */
    public static function objects(): iterable
    {
        yield 'Database' => ['database'];
        yield 'Connection' => ['connection'];
        yield 'PreparedStatement' => ['statement'];
        yield 'QueryResult' => ['result'];
    }

    #[DataProvider('objects')]
    public function testCloneIsRefusedAndTheOriginalStaysUsable(string $kind): void
    {
        $database = Database::inMemory(connector: self::connectorUnderTest());
        $connection = $database->connect();
        $statement = $connection->prepare('RETURN 1');
        $result = $connection->query('RETURN 1');
        $original = ['database' => $database, 'connection' => $connection, 'statement' => $statement, 'result' => $result][$kind];

        try {
            // Through a closure, or PHPStan reports the refusal that this test is for.
            $copy = (static fn(object $object): object => clone $object)($original);
            self::fail('clone made a ' . $copy::class);
        } catch (\Error $e) {
            // PHP 8.5 added the word "method": "Call to private method X::__clone()".
            self::assertStringStartsWith('Call to private ', $e->getMessage());
            self::assertStringContainsString($original::class . '::__clone()', $e->getMessage());
        }

        gc_collect_cycles();

        self::assertSame(1, $result->fetchOne());
        self::assertSame(1, $statement->execute()->fetchOne());
        self::assertSame(1, $connection->query('RETURN 1')->fetchOne());
        $result->close();
        $statement->close();
        $connection->close();
        $database->close();
    }
}
