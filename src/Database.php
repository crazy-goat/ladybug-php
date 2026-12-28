<?php

declare(strict_types=1);

namespace Ladybug;

use Ladybug\Connector\Connector;
use Ladybug\Connector\ConnectorFactory;
use Ladybug\Connector\Handle;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\DatabaseException;
use Ladybug\Exception\IncompatibleLibraryException;
use Ladybug\Exception\InvalidArgumentException;

/**
 * An open LadybugDB database. Create one per data directory and share it; connections are
 * cheap, databases are not.
 *
 *     $db = new Database('/var/data/graph.lbdb');
 *     $conn = $db->connect();
 *
 * Closing is optional — the destructor releases the C resources — but explicit close()
 * makes the moment of release predictable, which matters for read-write databases since
 * they hold a lock on the directory.
 */
final class Database
{
    private readonly Connector $connector;

    private readonly Handle $handle;

    private bool $closed = false;

    /**
     * The connections that are still alive, in the order connect() made them. A dropped one
     * leaves no entry behind.
     *
     * @var \WeakMap<Connection, true>
     */
    private \WeakMap $connections;

    /**
     * @throws InvalidArgumentException     on a path with a NUL byte, on a path that is too long, or on
     *                                      a relative path when the working directory cannot be read
     * @throws IncompatibleLibraryException if no connector is usable because of the liblbug version
     * @throws ConnectorException           if no connector is usable
     * @throws DatabaseException            if liblbug cannot open the database
     */
    public function __construct(
        public readonly string $path,
        public readonly Config $config = new Config(),
        ?Connector $connector = null,
    ) {
        // liblbug takes a C string, so it would open the path that ends at the NUL.
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException('Cannot open a database path with a NUL byte: liblbug would cut it there.');
        }

        PathLimit::check($path, $config->readOnly === true);

        $this->connections = new \WeakMap();
        $this->connector = $connector ?? ConnectorFactory::create($config);
        $this->handle = $this->connector->openDatabase(PathLimit::forConnector($path), $config);
    }

    /** A clone would share the native handle. */
    private function __clone() {}

    /**
     * An in-memory database, discarded when the process ends. Handy for tests and for
     * one-off graph computations.
     *
     * @throws IncompatibleLibraryException as for the constructor
     * @throws ConnectorException           if no connector is usable, as for the constructor
     * @throws DatabaseException            if liblbug cannot open the database
     */
    public static function inMemory(Config $config = new Config(), ?Connector $connector = null): self
    {
        return new self('', $config, $connector);
    }

    /**
     * @throws DatabaseException if the database is closed or liblbug cannot open a connection
     */
    public function connect(): Connection
    {
        $this->assertOpen();
        $connection = new Connection($this->connector, $this->connector->connect($this->handle), $this);
        $this->connections[$connection] = true;

        return $connection;
    }

    /** Which backend this database is running on: 'ext' or 'ffi'. */
    public function connectorId(): string
    {
        return $this->connector->id();
    }

    public function libraryVersion(): string
    {
        return $this->connector->libraryVersion();
    }

    /** @internal */
    public function connector(): Connector
    {
        return $this->connector;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        // Connections must go first: liblbug's connection destructor touches the database.
        foreach ($this->connections as $connection => $_) {
            $connection->close();
        }

        $this->connector->closeDatabase($this->handle);
    }

    public function __destruct()
    {
        $this->close();
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new DatabaseException("The database at \"{$this->path}\" is closed.");
        }
    }
}
