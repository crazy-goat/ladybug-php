<?php

declare(strict_types=1);

namespace Ladybug\Connector;

use Ladybug\Config;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\DatabaseException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;
use Ladybug\Type\DataType;

/**
 * The low-level contract: one PHP method per meaningful LadybugDB C API call, with no
 * ergonomics layered on top. Implemented once per backend (native extension, FFI).
 *
 * Design rules that keep the two implementations honest:
 *
 *  - Handles are opaque. Callers never inspect them, connectors never accept a foreign one.
 *  - Value conversion happens *inside* the connector. The extension does it in C, the FFI
 *    connector does it in PHP; either way the upper layers only ever see PHP values. This
 *    is the single hottest path in the library and the only place the two backends are
 *    allowed to differ in performance.
 *  - Errors are exceptions, never return codes. `lbug_state != LbugSuccess` becomes a
 *    Ladybug\Exception\* throw, so the upper layers have no error handling of their own.
 *  - Every open() has a matching close(); double-close is a no-op, use-after-close throws:
 *    ConnectionException for a statement or a result whose connection was closed, else
 *    ConnectorException. A handle of another connector or kind is a ConnectorException too.
 *    The @throws tags of the methods do not repeat this.
 *
 * ## Backward compatibility
 *
 * Calling these methods, and passing a connector to {@see \Ladybug\Database}, is covered by
 * this library's version guarantee. **Implementing this interface is not.** It is one method
 * per liblbug C call and liblbug is itself pre-1.0, so methods will be added as the C API
 * grows — in minor releases, not major ones. A third-party connector (a fake in a test suite,
 * a backend of your own) can therefore stop satisfying the interface on a minor upgrade.
 *
 * The same applies to {@see Handle}, which exists only because these signatures need a type.
 *
 * If that trade is wrong for you, pin an exact version; the alternative was freezing the C
 * surface of a pre-1.0 database at our own 1.0.
 */
interface Connector
{
    /** Whether this backend can run in the current process (extension loaded, library found). */
    public static function isAvailable(): bool;

    /** Stable identifier used in config and diagnostics: 'ext' or 'ffi'. */
    public function id(): string;

    /** Higher wins when the factory picks a backend automatically. */
    public static function priority(): int;

    /** The liblbug version this connector is bound to, e.g. "0.24.1". */
    public function libraryVersion(): string;

    // -- database ---------------------------------------------------------------------

    /**
     * @throws DatabaseException if liblbug cannot open the database
     */
    public function openDatabase(string $path, Config $config): Handle;

    public function closeDatabase(Handle $database): void;

    // -- connection -------------------------------------------------------------------

    /**
     * @throws DatabaseException if liblbug cannot open a connection
     */
    public function connect(Handle $database): Handle;

    public function closeConnection(Handle $connection): void;

    /**
     * @throws ConnectorException if liblbug refuses the value
     */
    public function setMaxThreads(Handle $connection, int $threads): void;

    /**
     * @throws ConnectorException if liblbug refuses the value
     */
    public function setQueryTimeout(Handle $connection, int $timeoutMs): void;

    /** Aborts the query currently running on this connection, from another thread/process. */
    public function interrupt(Handle $connection): void;

    // -- query ------------------------------------------------------------------------

    /**
     * Runs Cypher directly. Multiple statements separated by ';' produce a result chain.
     *
     * @throws QueryException if liblbug refuses the statement
     */
    public function query(Handle $connection, string $cypher): Handle;

    /**
     * @throws QueryException if liblbug cannot prepare the statement
     */
    public function prepare(Handle $connection, string $cypher): Handle;

    /**
     * A DateTimeInterface is bound with its own wall time, which liblbug reads as UTC.
     * PreparedStatement converts to UTC first; a direct caller of this method does that itself.
     *
     * @param array<array-key, mixed> $parameters keyed by $name, without the '$'
     *
     * @throws QueryException if a parameter cannot be bound or the execution fails
     */
    public function execute(Handle $connection, Handle $statement, array $parameters = []): Handle;

    public function closeStatement(Handle $statement): void;

    // -- result -----------------------------------------------------------------------

    /** @return list<string> */
    public function columnNames(Handle $result): array;

    /**
     * @return list<DataType>
     *
     * @throws ConnectorException if the type of a column cannot be read
     */
    public function columnTypes(Handle $result): array;

    public function rowCount(Handle $result): int;

    /**
     * The next row as a positional list of PHP values, or null when exhausted.
     *
     * @return list<mixed>|null
     *
     * @throws QueryException     if the next row cannot be read
     * @throws ConnectorException if a value cannot be converted to PHP
     * @throws TypeException      (FFI) on a timestamp or a path that cannot be converted
     */
    public function fetch(Handle $result): ?array;

    public function rewind(Handle $result): void;

    /**
     * The next result in a multi-statement chain, or null if this was the last one.
     *
     * @throws QueryException if the next statement failed
     */
    public function nextResultSet(Handle $result): ?Handle;

    /** @return array{compilingTimeMs: float, executionTimeMs: float} */
    public function summary(Handle $result): array;

    public function closeResult(Handle $result): void;
}
