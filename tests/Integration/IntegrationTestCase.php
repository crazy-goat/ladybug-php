<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Config;
use Ladybug\Connection;
use Ladybug\Connector\Connector;
use Ladybug\Connector\ConnectorFactory;
use Ladybug\Connector\Handle;
use Ladybug\Database;
use Ladybug\Exception\ConnectorException;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that talk to a real database.
 *
 * The backend comes from LADYBUG_CONNECTOR when set, otherwise from the factory, so the
 * same suite can be run twice — once per connector — to prove the two implementations
 * behave identically:
 *
 *     LADYBUG_CONNECTOR=ffi vendor/bin/phpunit --testsuite integration
 *     LADYBUG_CONNECTOR=ext vendor/bin/phpunit --testsuite integration
 */
abstract class IntegrationTestCase extends TestCase
{
    protected Database $database;

    protected Connection $connection;

    private string $workDirectory = '';

    /** @var list<array{Connector, Handle}> */
    private array $rawDatabases = [];

    protected function setUp(): void
    {
        $connector = self::connectorUnderTest();

        $this->workDirectory = sys_get_temp_dir() . '/ladybug-php-' . bin2hex(random_bytes(6));
        if (!mkdir($this->workDirectory, 0o777, true) && !is_dir($this->workDirectory)) {
            self::fail("Could not create the temporary directory {$this->workDirectory}");
        }

        $this->database = new Database($this->databasePath(), connector: $connector);
        $this->connection = $this->database->connect();
    }

    protected function tearDown(): void
    {
        foreach ($this->rawDatabases as [$connector, $database]) {
            // The FFI connector refuses a second close, and some tests close it themselves.
            if ($database->isOpen()) {
                $connector->closeDatabase($database);
            }
        }
        $this->rawDatabases = [];

        // A subclass that skips before calling parent::setUp() never got a database, and
        // tearDown still runs — reaching for the typed property there turns a skip into an
        // error.
        if (isset($this->database)) {
            $this->database->close();
        }

        $this->removeWorkDirectory();
    }

    protected function databasePath(): string
    {
        return $this->workDirectory . '/graph.lbdb';
    }

    /** Reopens the same directory, e.g. to check that data survived. */
    protected function reopen(Config $config = new Config()): Database
    {
        return new Database($this->databasePath(), $config, self::connectorUnderTest());
    }

    /**
     * Opens an in-memory database on the connector itself and closes it in tearDown(). An open
     * database reserves 8 TB of address space, and the FFI connector does not free a dropped
     * handle, so about 15 of them make every later open fail.
     */
    protected function openRawDatabase(Connector $connector): Handle
    {
        $database = $connector->openDatabase(':memory:', new Config());
        $this->rawDatabases[] = [$connector, $database];

        return $database;
    }

    protected static function connectorUnderTest(): Connector
    {
        $requested = getenv('LADYBUG_CONNECTOR');
        $config = \is_string($requested) && $requested !== '' ? new Config(connector: $requested) : null;

        try {
            return ConnectorFactory::create($config);
        } catch (ConnectorException $e) {
            self::markTestSkipped('No usable LadybugDB connector: ' . $e->getMessage());
        }
    }

    /** A Person/Knows schema, used by most of the graph-shaped tests. */
    protected function createPersonSchema(): void
    {
        $this->connection->run(
            'CREATE NODE TABLE Person(name STRING, age INT64, score DOUBLE, active BOOLEAN, PRIMARY KEY(name))',
        );
        $this->connection->run('CREATE REL TABLE Knows(FROM Person TO Person, since INT64)');
    }

    private function removeWorkDirectory(): void
    {
        if ($this->workDirectory === '' || !is_dir($this->workDirectory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->workDirectory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->workDirectory);
    }
}
