<?php

declare(strict_types=1);

namespace Ladybug\Connector\Ffi;

use FFI;
use FFI\CData;
use FFI\Exception;
use Ladybug\Config;
use Ladybug\Connector\Connector;
use Ladybug\Connector\Handle;
use Ladybug\Connector\LibraryVersion;
use Ladybug\Connector\OpenFailure;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\DatabaseException;
use Ladybug\Exception\IncompatibleLibraryException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;
use Ladybug\Type\DataType;

/**
 * Talks to liblbug through PHP's FFI. Needs no compilation — just the shared library —
 * at the cost of doing value conversion in PHP, which makes row fetching several times
 * slower than the native extension.
 */
final readonly class FfiConnector implements Connector
{
    private const OK = 0;

    private \FFI $ffi;

    private ValueReader $reader;

    /**
     * @throws ConnectorException           if ext-ffi is missing, or liblbug is not found or does not load
     * @throws IncompatibleLibraryException if the version of liblbug is not supported
     */
    public function __construct(?string $libraryPath = null)
    {
        if (!\extension_loaded('FFI')) {
            throw new ConnectorException('The FFI connector requires ext-ffi (php.ini: ffi.enable=1).');
        }

        $path = LibraryLocator::findOrFail($libraryPath);
        try {
            $ffi = LibraryLoader::cdef(Cdef::source(), $path);
        } catch (Exception $e) {
            throw new ConnectorException("Failed to load liblbug from {$path}: {$e->getMessage()}", $e->getCode(), previous: $e);
        }

        $this->ffi = $ffi;
        $this->reader = new ValueReader($ffi);

        // Before anything that passes a struct across the boundary. lbug_get_version()
        // only returns a string, so it is safe to call even against a mismatched library.
        LibraryVersion::assertSupported($this->libraryVersion(), 'FFI');
    }

    public static function isAvailable(): bool
    {
        return self::ffiIsUsable()
            && ($path = LibraryLocator::find()) !== null
            && LibraryLoader::refusal($path) === null;
    }

    /**
     * The extension being loaded is not on its own enough: ffi.enable can forbid FFI::cdef().
     */
    public static function ffiIsUsable(): bool
    {
        if (!\extension_loaded('FFI') || !class_exists(\FFI::class)) {
            return false;
        }

        return LibraryLoader::isCdefAllowed();
    }

    public function id(): string
    {
        return 'ffi';
    }

    public static function priority(): int
    {
        return 10;
    }

    public function libraryVersion(): string
    {
        // Deliberately not falling back to the version we were built against: reporting a
        // version we did not actually read would defeat the compatibility check below.
        return $this->takeString($this->ffi->lbug_get_version()) ?? '';
    }

    // -- database ---------------------------------------------------------------------

    public function openDatabase(string $path, Config $config): Handle
    {
        $systemConfig = $this->systemConfig($config);

        $database = $this->alloc('lbug_database');
        $state = $this->ffi->lbug_database_init($path, $systemConfig, \FFI::addr($database));
        if ($state !== self::OK) {
            $reason = $this->takeString($this->ffi->lbug_get_last_error()) ?? 'unknown';

            throw new DatabaseException(OpenFailure::message($path, $reason));
        }

        return new FfiHandle('database', $database);
    }

    public function closeDatabase(Handle $database): void
    {
        $this->close($this->handle($database, 'database'));
    }

    // -- connection -------------------------------------------------------------------

    public function connect(Handle $database): Handle
    {
        $handle = $this->handle($database, 'database');

        return $this->held($handle, function () use ($handle): Handle {
            $connection = $this->alloc('lbug_connection');
            $state = $this->ffi->lbug_connection_init(\FFI::addr($handle->data()), \FFI::addr($connection));
            if ($state !== self::OK) {
                throw new DatabaseException('Could not open a connection to the database.');
            }

            return new FfiHandle('connection', $connection, $handle);
        });
    }

    public function closeConnection(Handle $connection): void
    {
        $this->close($this->handle($connection, 'connection'));
    }

    public function setMaxThreads(Handle $connection, int $threads): void
    {
        $handle = $this->handle($connection, 'connection');

        $this->held($handle, function () use ($handle, $threads): void {
            $state = $this->ffi->lbug_connection_set_max_num_thread_for_exec(\FFI::addr($handle->data()), $threads);
            if ($state !== self::OK) {
                throw new ConnectorException("Could not set the thread count to {$threads}.");
            }
        });
    }

    public function setQueryTimeout(Handle $connection, int $timeoutMs): void
    {
        $handle = $this->handle($connection, 'connection');

        $this->held($handle, function () use ($handle, $timeoutMs): void {
            $state = $this->ffi->lbug_connection_set_query_timeout(\FFI::addr($handle->data()), $timeoutMs);
            if ($state !== self::OK) {
                throw new ConnectorException("Could not set the query timeout to {$timeoutMs} ms.");
            }
        });
    }

    public function interrupt(Handle $connection): void
    {
        $handle = $this->handle($connection, 'connection');

        $this->held($handle, function () use ($handle): void {
            $this->ffi->lbug_connection_interrupt(\FFI::addr($handle->data()));
        });
    }

    // -- query ------------------------------------------------------------------------

    public function query(Handle $connection, string $cypher): Handle
    {
        $handle = $this->handle($connection, 'connection');

        return $this->held($handle, function () use ($handle, $cypher): Handle {
            $result = $this->alloc('lbug_query_result');
            $this->ffi->lbug_connection_query(\FFI::addr($handle->data()), $cypher, \FFI::addr($result));

            return $this->checkedResult($result, $handle, $cypher);
        });
    }

    public function prepare(Handle $connection, string $cypher): Handle
    {
        $handle = $this->handle($connection, 'connection');

        return $this->held($handle, function () use ($handle, $cypher): Handle {
            $statement = $this->alloc('lbug_prepared_statement');
            $this->ffi->lbug_connection_prepare(\FFI::addr($handle->data()), $cypher, \FFI::addr($statement));

            if (!$this->ffi->lbug_prepared_statement_is_success(\FFI::addr($statement))) {
                $message = $this->takeString(
                    $this->ffi->lbug_prepared_statement_get_error_message(\FFI::addr($statement)),
                );
                $this->ffi->lbug_prepared_statement_destroy(\FFI::addr($statement));
                throw new QueryException($message ?? 'Failed to prepare the statement.', $cypher);
            }

            return new FfiHandle('statement', $statement, $handle);
        });
    }

    /** @param array<array-key, mixed> $parameters */
    public function execute(Handle $connection, Handle $statement, array $parameters = []): Handle
    {
        $connectionHandle = $this->handle($connection, 'connection');
        $statementHandle = $this->handle($statement, 'statement');

        // The statement may belong to another database than the connection, so both are held.
        return $this->held($connectionHandle, function () use ($parameters, $statementHandle, $connectionHandle): Handle {
            // Refused here, in the order of the extension: else bind() reports the statement first.
            $connectionHandle->data();
            $statementHandle->data();

            foreach ($parameters as $name => $value) {
                // $0 and $1 are valid Cypher names, and PHP turns the key '1' into the integer 1.
                $this->bind($connectionHandle, $statementHandle, (string) $name, $value);
            }

            $result = $this->alloc('lbug_query_result');
            $this->ffi->lbug_connection_execute(
                \FFI::addr($connectionHandle->data()),
                \FFI::addr($statementHandle->data()),
                \FFI::addr($result),
            );

            return $this->checkedResult($result, $connectionHandle, null, $parameters);
        }, $statementHandle);
    }

    public function closeStatement(Handle $statement): void
    {
        $this->close($this->handle($statement, 'statement'));
    }

    private function bind(FfiHandle $connection, FfiHandle $statement, string $name, mixed $value): void
    {
        // format() and __toString() are userland and may close a handle: call them before data().
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s.u');
        } elseif ($value instanceof \DateInterval) {
            // Before Stringable: an interval that is also Stringable is bound as an interval.
            $value = $this->intervalStruct($name, $value);
        } elseif ($value instanceof \Stringable) {
            $value = (string) $value;
        }

        $address = \FFI::addr($statement->data());
        $connection->data();

        $state = match (true) {
            $value === null => $this->bindNull($address, $name),
            \is_bool($value) => $this->ffi->lbug_prepared_statement_bind_bool($address, $name, $value),
            \is_int($value) => $this->ffi->lbug_prepared_statement_bind_int64($address, $name, $value),
            \is_float($value) => $this->ffi->lbug_prepared_statement_bind_double($address, $name, $value),
            \is_string($value) => $this->ffi->lbug_prepared_statement_bind_string($address, $name, $value),
            $value instanceof CData => $this->ffi->lbug_prepared_statement_bind_interval($address, $name, $value),
            default => throw new QueryException(\sprintf(
                'Cannot bind $%s: %s is not supported. Use scalars, null, DateTimeInterface, DateInterval, Stringable, or pass a Cypher literal.',
                $name,
                get_debug_type($value),
            )),
        };

        if ($state !== self::OK) {
            throw new QueryException("Could not bind parameter \$$name. Is it declared in the query?");
        }
    }

    /**
     * The months, days and microseconds of an interval, each with the sign of `invert`. `days`,
     * the total that diff() adds, is not used: y, m and d hold the value.
     *
     * The base methods of DateInterval are called, so that a subclass cannot answer for them.
     */
    private function intervalStruct(string $name, \DateInterval $value): CData
    {
        static $serialize = new \ReflectionMethod(\DateInterval::class, '__serialize');
        static $format = new \ReflectionMethod(\DateInterval::class, 'format');

        try {
            /** @var array{from_string: bool, y: int, m: int, d: int, h: int, i: int, s: int, invert: int} $fields */
            $fields = $serialize->invoke($value);
        } catch (\Error $e) {
            throw new TypeException("Cannot bind \$$name: the DateInterval is not initialised by its constructor.", 0, $e);
        }

        if ($fields['from_string']) {
            throw new TypeException("Cannot bind \$$name: a DateInterval from createFromDateString() has no fields.");
        }

        $sign = $fields['invert'] !== 0 ? -1 : 1;
        $months = $sign * ($fields['y'] * 12 + $fields['m']);
        $days = $sign * $fields['d'];
        // %f is the exact count of microseconds; the float property f is not.
        $micros = $sign * (($fields['h'] * 3600 + $fields['i'] * 60 + $fields['s']) * 1_000_000
            + (int) $format->invoke($value, '%f'));

        // An integer that overflows becomes a float.
        if (!\is_int($months) || $months < -2147483648 || $months > 2147483647
            || !\is_int($days) || $days < -2147483648 || $days > 2147483647
            || !\is_int($micros)
        ) {
            throw new TypeException("Cannot bind \$$name: the DateInterval is out of the range of INTERVAL.");
        }

        $interval = $this->alloc('lbug_interval_t');
        $interval->months = $months;
        $interval->days = $days;
        $interval->micros = $micros;

        return $interval;
    }

    /**
     * There is no bind_null, so we build a NULL value and bind that. Note that
     * lbug_value_create_null() *returns* an owned pointer rather than filling an out
     * parameter, unlike every other constructor in the header.
     */
    private function bindNull(CData $statement, string $name): int
    {
        $null = $this->ffi->lbug_value_create_null();
        try {
            return $this->ffi->lbug_prepared_statement_bind_value($statement, $name, $null);
        } finally {
            $this->ffi->lbug_value_destroy($null);
        }
    }

    // -- result -----------------------------------------------------------------------

    public function columnNames(Handle $result): array
    {
        $handle = $this->handle($result, 'result');

        return $this->held($handle, function () use ($handle): array {
            $address = \FFI::addr($handle->data());
            $count = $this->ffi->lbug_query_result_get_num_columns($address);

            $names = [];
            for ($i = 0; $i < $count; ++$i) {
                $out = $this->alloc('char*');
                $this->ffi->lbug_query_result_get_column_name($address, $i, \FFI::addr($out));
                $names[] = $this->takeString($out) ?? "column_{$i}";
            }

            return $names;
        });
    }

    public function columnTypes(Handle $result): array
    {
        $handle = $this->handle($result, 'result');

        return $this->held($handle, function () use ($handle): array {
            $address = \FFI::addr($handle->data());
            $count = $this->ffi->lbug_query_result_get_num_columns($address);

            $types = [];
            for ($i = 0; $i < $count; ++$i) {
                $type = $this->alloc('lbug_logical_type');
                $this->ffi->lbug_query_result_get_column_data_type($address, $i, \FFI::addr($type));
                try {
                    // Unknown ids come from loaded extensions, not from a newer liblbug — the
                    // version check rules that out — so degrade instead of failing the query.
                    $id = $this->ffi->lbug_data_type_get_id(\FFI::addr($type));
                    $types[] = DataType::tryFrom($id) ?? DataType::Unknown;
                } finally {
                    $this->ffi->lbug_data_type_destroy(\FFI::addr($type));
                }
            }

            return $types;
        });
    }

    public function rowCount(Handle $result): int
    {
        $handle = $this->handle($result, 'result');

        return $this->held($handle, function () use ($handle): int {
            return (int) $this->ffi->lbug_query_result_get_num_tuples(\FFI::addr($handle->data()));
        });
    }

    public function fetch(Handle $result): ?array
    {
        $handle = $this->handle($result, 'result');
        // Userland can run at any point of the read (a signal handler, a destructor, an
        // autoloader) and close a handle, so nothing is destroyed until the row is read.
        // Not held(): a closure per row would cost too much.
        $guard = $handle->guard;
        ++$guard->held;
        try {
            $address = \FFI::addr($handle->data());

            if (!$this->ffi->lbug_query_result_has_next($address)) {
                return null;
            }

            $tuple = $this->alloc('lbug_flat_tuple');
            if ($this->ffi->lbug_query_result_get_next($address, \FFI::addr($tuple)) !== self::OK) {
                throw new QueryException('Failed to read the next row from the query result.');
            }

            try {
                // liblbug builds the tuple's values from the column types, so they cannot differ
                // from row to row and need to be asked for only once.
                $types = $handle->columnTypes ??= $this->columnTypes($handle);
                $row = [];
                // One handle for every column; local, so another open result cannot touch it.
                $value = $this->alloc('lbug_value');
                // Taken once: an address is a new CData, and every column would make three.
                $tupleAddress = \FFI::addr($tuple);
                $valueAddress = \FFI::addr($value);
                foreach ($types as $i => $type) {
                    if ($this->ffi->lbug_flat_tuple_get_value($tupleAddress, $i, $valueAddress) !== self::OK) {
                        throw new QueryException("Failed to read column {$i} of a row from the query result.");
                    }
                    try {
                        $row[] = $this->reader->read($value, $type);
                    } finally {
                        $this->ffi->lbug_value_destroy($valueAddress);
                    }
                }

                return $row;
            } finally {
                $this->ffi->lbug_flat_tuple_destroy(\FFI::addr($tuple));
            }
        } finally {
            if (--$guard->held === 0 && $guard->closed !== []) {
                $this->destroyClosed($guard);
            }
        }
    }

    public function rewind(Handle $result): void
    {
        $handle = $this->handle($result, 'result');

        $this->held($handle, function () use ($handle): void {
            $this->ffi->lbug_query_result_reset_iterator(\FFI::addr($handle->data()));
        });
    }

    public function nextResultSet(Handle $result): ?Handle
    {
        $handle = $this->handle($result, 'result');

        return $this->held($handle, function () use ($handle): ?Handle {
            $address = \FFI::addr($handle->data());

            if (!$this->ffi->lbug_query_result_has_next_query_result($address)) {
                return null;
            }

            $next = $this->alloc('lbug_query_result');
            if ($this->ffi->lbug_query_result_get_next_query_result($address, \FFI::addr($next)) !== self::OK) {
                throw new QueryException('Failed to advance to the next result in the statement chain.');
            }

            $connection = $handle->parent();
            \assert($connection instanceof FfiHandle);

            $successor = $this->checkedResult($next, $connection, null);
            $successor->follow($handle);

            return $successor;
        });
    }

    public function summary(Handle $result): array
    {
        $handle = $this->handle($result, 'result');

        return $this->held($handle, function () use ($handle): array {
            $summary = $this->alloc('lbug_query_summary');
            if ($this->ffi->lbug_query_result_get_query_summary(\FFI::addr($handle->data()), \FFI::addr($summary)) !== self::OK) {
                return ['compilingTimeMs' => 0.0, 'executionTimeMs' => 0.0];
            }

            try {
                return [
                    'compilingTimeMs' => (float) $this->ffi->lbug_query_summary_get_compiling_time(\FFI::addr($summary)),
                    'executionTimeMs' => (float) $this->ffi->lbug_query_summary_get_execution_time(\FFI::addr($summary)),
                ];
            } finally {
                $this->ffi->lbug_query_summary_destroy(\FFI::addr($summary));
            }
        });
    }

    public function closeResult(Handle $result): void
    {
        $this->close($this->handle($result, 'result'));
    }

    // -- internals --------------------------------------------------------------------

    /**
     * Closes a handle and frees its native memory, after that of its live children: liblbug
     * crashes when a result or a connection is destroyed after its database. The same order as
     * the node tree of the extension.
     */
    private function close(FfiHandle $handle): void
    {
        // The first result of a chain owns the later ones: the last of them destroys it.
        if (!$handle->markClosed() || $handle->hasSuccessors()) {
            return;
        }

        $guard = $handle->guard;
        $guard->closed[] = $handle;

        // After a fatal error the call that holds the guard never continues.
        if ($guard->held === 0 || $this->afterFatalError()) {
            $this->destroyClosed($guard);
        }
    }

    /**
     * Runs $use, which works with native memory of the database of $handle. A close that happens
     * meanwhile marks the handle at once, and its memory is destroyed after $use.
     *
     * @template T
     * @param \Closure(): T $use
     * @param FfiHandle|null $also a handle of which $use needs the database too
     * @return T
     */
    private function held(FfiHandle $handle, \Closure $use, ?FfiHandle $also = null): mixed
    {
        $guards = [$handle->guard];
        if ($also instanceof FfiHandle) {
            $guards[] = $also->guard;
        }

        foreach ($guards as $guard) {
            ++$guard->held;
        }

        try {
            return $use();
        } finally {
            foreach ($guards as $guard) {
                if (--$guard->held === 0 && $guard->closed !== []) {
                    $this->destroyClosed($guard);
                }
            }
        }
    }

    private function destroyClosed(FfiGuard $guard): void
    {
        // Held here too: a close that interrupts a destroy waits for it to end.
        do {
            ++$guard->held;
            try {
                while (($handle = array_shift($guard->closed)) instanceof FfiHandle) {
                    // Asked again here: the held call may have added a later result to the chain
                    // after close(). The last of them destroys this one.
                    if (!$handle->hasSuccessors()) {
                        $this->destroy($handle);
                    }
                }
            } finally {
                --$guard->held;
            }
        } while ($guard->held === 0 && $guard->closed !== []);
    }

    private function destroy(FfiHandle $handle): void
    {
        foreach ($handle->children() as $child) {
            $this->destroy($child);
        }

        $data = $handle->takeForDestroy();
        if (!$data instanceof CData) {
            return;
        }

        match ($handle->kind()) {
            'database' => $this->ffi->lbug_database_destroy(\FFI::addr($data)),
            'connection' => $this->ffi->lbug_connection_destroy(\FFI::addr($data)),
            'statement' => $this->ffi->lbug_prepared_statement_destroy(\FFI::addr($data)),
            default => $this->ffi->lbug_query_result_destroy(\FFI::addr($data)),
        };

        $head = $handle->leaveChain();
        if ($head instanceof FfiHandle) {
            $this->destroy($head);
        }
    }

    private function afterFatalError(): bool
    {
        $fatal = \E_ERROR | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR | \E_RECOVERABLE_ERROR;

        return ((error_get_last()['type'] ?? 0) & $fatal) !== 0;
    }

    /**
     * Turns a freshly produced lbug_query_result into a handle, converting a failed
     * result into a QueryException and freeing it before the throw.
     *
     * @param array<array-key, mixed> $parameters
     */
    private function checkedResult(CData $result, ?FfiHandle $parent, ?string $cypher, array $parameters = []): FfiHandle
    {
        if (!$this->ffi->lbug_query_result_is_success(\FFI::addr($result))) {
            $message = $this->takeString($this->ffi->lbug_query_result_get_error_message(\FFI::addr($result)));
            $this->ffi->lbug_query_result_destroy(\FFI::addr($result));
            throw new QueryException($message ?? 'Query failed.', $cypher, $parameters);
        }

        return new FfiHandle('result', $result, $parent);
    }

    /**
     * Builds an lbug_system_config, starting from liblbug's defaults and overwriting only
     * the fields the caller actually set.
     */
    private function systemConfig(Config $config): CData
    {
        /** @var FFI\CData $systemConfig */
        $systemConfig = $this->ffi->lbug_default_system_config();

        foreach ([
            'buffer_pool_size' => $config->bufferPoolSize,
            'max_num_threads' => $config->maxThreads,
            'enable_compression' => $config->compression,
            'read_only' => $config->readOnly,
            'max_db_size' => $config->maxDbSize,
            'auto_checkpoint' => $config->autoCheckpoint,
            'checkpoint_threshold' => $config->checkpointThreshold,
            'enable_multi_writes' => $config->enableMultiWrites,
        ] as $field => $value) {
            if ($value !== null) {
                $systemConfig->{$field} = $value;
            }
        }

        return $systemConfig;
    }

    /**
     * Allocates an owned C struct. FFI::new() is nullable in the type stubs and returns
     * null when the request cannot be satisfied, which must not be passed on to liblbug.
     */
    private function alloc(string $type): CData
    {
        $data = $this->ffi->new($type);
        if (!$data instanceof CData) {
            throw new ConnectorException("Could not allocate a {$type} for liblbug.");
        }

        return $data;
    }

    /** Reads a char* that liblbug allocated, then frees it. */
    private function takeString(?CData $pointer): ?string
    {
        if (!$pointer instanceof CData || \FFI::isNull($pointer)) {
            return null;
        }

        try {
            return \FFI::string($pointer);
        } finally {
            $this->ffi->lbug_destroy_string($pointer);
        }
    }

    private function handle(Handle $handle, string $expectedKind): FfiHandle
    {
        if (!$handle instanceof FfiHandle) {
            throw new ConnectorException(\sprintf(
                'Handle mismatch: the FFI connector received a %s. Handles cannot be shared between connectors.',
                $handle::class,
            ));
        }

        if ($handle->kind() !== $expectedKind) {
            throw new ConnectorException("Expected a {$expectedKind} handle, got a {$handle->kind()} handle.");
        }

        return $handle;
    }
}
