<?php

declare(strict_types=1);

namespace Ladybug;

use Ladybug\Bulk\CsvSpool;
use Ladybug\Connector\Connector;
use Ladybug\Connector\Handle;
use Ladybug\Exception\ConnectionException;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;

/**
 * A connection to a database. Thread-safe on the C side, but a PHP process is
 * single-threaded, so the usual reason to open several is concurrency across workers.
 *
 *     $conn->run('CREATE NODE TABLE Person(name STRING, PRIMARY KEY(name))');
 *     $rows = $conn->query('MATCH (p:Person) WHERE p.age > $min RETURN p.name', ['min' => 30])->fetchAll();
 */
final class Connection
{
    /** Prepared statements are cached by Cypher text, the way most database clients do it. */
    private const STATEMENT_CACHE_SIZE = 64;

    /** @var array<string, PreparedStatement> */
    private array $statementCache = [];

    /**
     * Every statement prepared here that is still alive, cached or not. An evicted statement
     * may still be held by its caller, and close() must free it before the connection.
     *
     * @var \WeakMap<PreparedStatement, true>
     */
    private \WeakMap $statements;

    private bool $closed = false;

    private readonly TransactionState $transaction;

    /** @internal use Database::connect() */
    public function __construct(
        private readonly Connector $connector,
        private readonly Handle $handle,
        private readonly Database $database,
    ) {
        $this->statements = new \WeakMap();
        $this->transaction = new TransactionState();
    }

    /** A clone would share the native handle. */
    private function __clone() {}

    /**
     * Runs a query and returns its result. With parameters it prepares (and caches) the
     * statement; without them it goes straight to liblbug's direct query path. Several
     * statements separated by ';' give the result of the first one, and nextResultSet() gives
     * the next ones.
     *
     * @param array<array-key, mixed> $parameters keyed without the leading '$'
     *
     * An exception from __toString() of a Stringable parameter passes through.
     *
     * @throws ConnectionException      if the connection is closed
     * @throws QueryException           if liblbug refuses a statement, also a later one, if a parameter has
     *                                  a type that cannot be bound, or if the transaction() of this
     *                                  connection failed
     * @throws InvalidArgumentException on a query text or a parameter name with a NUL byte
     * @throws TypeException            on a string or Stringable parameter with a NUL byte
     */
    public function query(string $cypher, array $parameters = []): QueryResult
    {
        $this->assertOpen();

        $this->transaction->assertUsable($cypher, $parameters);

        if ($parameters === []) {
            $this->assertNoNulByte($cypher);
            $result = $this->directQuery($cypher);

            // liblbug reports a failed later statement only when its result set is asked
            // for. By then it has run the statements up to the first failed one; after a
            // syntax error it has run none, and directQuery() has thrown.
            $this->transaction->watch($result->readAhead(...));

            return $result;
        }

        return $this->prepare($cypher)->execute($parameters);
    }

    /**
     * Runs a query whose rows you do not care about (DDL, writes) and returns the number
     * of rows the statement reported. Frees the result immediately. For several statements
     * separated by ';' the number is that of the first one; an error of any of them is thrown.
     *
     * An exception from __toString() of a Stringable parameter passes through.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws ConnectionException      if the connection is closed
     * @throws QueryException           if liblbug refuses a statement, also a later one, if a parameter has
     *                                  a type that cannot be bound, or if the transaction() of this
     *                                  connection failed
     * @throws InvalidArgumentException on a query text or a parameter name with a NUL byte
     * @throws TypeException            on a string or Stringable parameter with a NUL byte
     */
    public function run(string $cypher, array $parameters = []): int
    {
        $result = $this->query($cypher, $parameters);
        try {
            return $result->count();
        } finally {
            $result->close();
        }
    }

    /**
     * Runs one or more statements separated by ';' and returns every result. Useful for
     * schema migrations, where a whole file is executed in one call.
     *
     * @return list<QueryResult>
     *
     * @throws ConnectionException      if the connection is closed
     * @throws QueryException           if a statement fails, or if the transaction() of this connection
     *                                  failed
     * @throws InvalidArgumentException on a query text with a NUL byte
     */
    public function queryMultiple(string $cypher): array
    {
        $this->assertOpen();
        $this->transaction->assertUsable($cypher);
        $this->assertNoNulByte($cypher);

        $first = $this->directQuery($cypher);
        $results = [$first];
        $current = $first;
        while (($next = $this->transaction->watch($current->nextResultSet(...))) instanceof QueryResult) {
            $results[] = $next;
            $current = $next;
        }

        return $results;
    }

    /**
     * @throws ConnectionException      if the connection is closed
     * @throws QueryException           if liblbug cannot prepare the statement
     * @throws InvalidArgumentException on a query text with a NUL byte
     */
    public function prepare(string $cypher): PreparedStatement
    {
        $this->assertOpen();
        $this->assertNoNulByte($cypher);

        if (isset($this->statementCache[$cypher])) {
            $statement = $this->statementCache[$cypher];
            unset($this->statementCache[$cypher]);

            // A statement the caller closed is useless; prepare it again below.
            if (!$statement->isClosed()) {
                // Refresh LRU position.
                $this->statementCache[$cypher] = $statement;

                return $statement;
            }
        }

        if (\count($this->statementCache) >= self::STATEMENT_CACHE_SIZE) {
            // Evicted, not closed: the caller may still hold the statement or stream a result
            // from it. Once nothing does, its destructor frees it.
            unset($this->statementCache[array_key_first($this->statementCache)]);
        }

        $statement = new PreparedStatement(
            $this->connector,
            $this->transaction->watch(fn(): Handle => $this->connector->prepare($this->handle, $cypher)),
            $this->handle,
            $cypher,
            $this,
            $this->transaction,
        );
        $this->statements[$statement] = true;

        return $this->statementCache[$cypher] = $statement;
    }

    /**
     * Runs $work inside an explicit transaction, committing on return and rolling back if
     * anything is thrown.
     *
     * A query error inside $work fails the whole transaction, also when $work catches it:
     * every later query on this connection is refused, and this method rolls back and
     * throws. A manual BEGIN has no such protection.
     *
     * A connection has one transaction. A nested call on it, also while a Fiber is suspended
     * in $work, is refused before any BEGIN, so it does not fail the running transaction. If no
     * query has failed in it, catch the exception to go on and commit, or let it out to roll
     * everything back. After a failed query the transaction cannot commit, and a nested call
     * throws the same exception as any other query. Do not call this after a manual BEGIN: liblbug refuses it and rolls the manual transaction
     * back. A transaction() on another connection commits or rolls back on its own.
     *
     * A generator function as $work returns a Generator, so its body runs only when that is
     * iterated: after COMMIT, without the protection of the transaction.
     *
     * @template T
     * @param callable(self): T $work
     * @return T
     *
     * @throws ConnectionException if the connection is closed, also when $work closed it and
     *                             returned
     * @throws QueryException      if BEGIN or COMMIT fails; on a nested call; or if the transaction
     *                             failed and $work returned normally (the query error is its
     *                             previous exception)
     * @throws \Throwable          whatever $work throws, after the ROLLBACK
     */
    public function transaction(callable $work, bool $readOnly = false): mixed
    {
        $this->assertOpen();
        // First, so that a failed transaction still reports the query error.
        $this->transaction->assertUsable('BEGIN TRANSACTION');
        if ($this->transaction->isActive()) {
            throw new QueryException('Nested transaction() calls are not supported on one connection.');
        }

        $this->run($readOnly ? 'BEGIN TRANSACTION READ ONLY' : 'BEGIN TRANSACTION');

        $this->transaction->begin();

        // finally, not catch: a Fiber that is destroyed while $work is suspended runs only
        // finally blocks. rollBack() throws nothing, so it hides no exception.
        $returned = false;
        try {
            $outcome = $work($this);
            $returned = true;
        } finally {
            $failure = $this->transaction->end();
            if (!$returned) {
                $this->rollBack();
            }
        }

        if ($failure instanceof QueryException) {
            $this->rollBack();

            throw $this->transaction->refusal($failure);
        }

        try {
            $this->run('COMMIT');
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        return $outcome;
    }

    private function rollBack(): void
    {
        try {
            $this->run('ROLLBACK');
        } catch (\Throwable) {
            // The failure that led here is what the caller needs to see. liblbug refuses
            // the ROLLBACK when it has already rolled back.
        }
    }

    private function directQuery(string $cypher): QueryResult
    {
        $handle = $this->transaction->watch(fn(): Handle => $this->connector->query($this->handle, $cypher));

        return new QueryResult($this->connector, $handle, $cypher, owner: $this);
    }

    /**
     * Bulk-loads rows into an existing table and returns how many landed.
     *
     * `COPY FROM` is liblbug's own bulk path and it reads a file, so the rows are spooled to
     * a temporary CSV and handed over. That is worth it: a loop of `CREATE` pays query
     * planning per row, while this hands liblbug the whole batch at once.
     *
     * ```php
     * $connection->copyInto('Person', [
     *     ['name' => 'Ada', 'age' => 36],
     *     ['name' => 'Alan', 'age' => 41],
     * ]);
     * ```
     *
     * Rows may be associative (the keys name the columns, taken from the first row) or lists
     * (positional, in the table's own column order). For a REL table the first two positions
     * are the FROM and TO primary keys. Every row must have the shape of the first one, and
     * positional rows as many values as the first.
     *
     * The table's columns are read once per call. A column name must be spelled as in the
     * table, and a row must have one value per column (without `$columns`: per column that is
     * not SERIAL), plus the two keys for a REL table.
     *
     * A `DateTimeInterface` is converted to UTC. For a DATE column or a DATE FROM or TO key it is
     * not: the day in its own zone is copied, and the time must be midnight there.
     *
     * A REL table with several FROM/TO pairs needs `$from` and `$to`, the node table names of one
     * pair. For a REL table, its pairs are read once per call. A `DateTimeInterface` key also
     * reads the columns of the two node tables.
     *
     * Values can be scalars, null, `DateTimeInterface` or `Stringable`. A `Stringable` object
     * is copied as its string. Lists, structs and maps have no CSV spelling. `copyInto()`
     * rejects them. It also rejects a `DateInterval`, also a `Stringable` subclass of it. Use
     * `CREATE` with parameters for those. For a `STRING` column, pass `(string) $interval` only for
     * a `Stringable` interval, such as `CarbonInterval`, and `$interval->format(...)` for a plain
     * `DateInterval`.
     *
     * @param iterable<array<string, mixed>|list<mixed>> $rows
     * @param list<string>|null                          $columns overrides the columns to copy
     * @param string|null                                $from    node table of the FROM keys
     * @param string|null                                $to      node table of the TO keys
     *
     * @throws ConnectionException      if the connection is closed
     * @throws InvalidArgumentException on an unusable or unknown table or column name, a row whose
     *                                  shape does not match the columns or the table, a missing,
     *                                  unknown or unwanted FROM/TO pair, or if the temporary file
     *                                  cannot be created or written
     * @throws TypeException            on a value CSV cannot carry (a list, a map, NAN or a string
     *                                  with a NUL byte), on a DateInterval, on an empty string for a
     *                                  column that is not STRING (liblbug would store NULL), and on
     *                                  a row that is a single null or has no value (liblbug would skip it)
     * @throws QueryException           if liblbug refuses a statement, such as for a table that does
     *                                  not exist, or if the transaction() of this connection failed
     *                                  and there are rows to copy
     * @throws \Throwable               whatever the iteration of $rows, or __toString() of a row value,
     *                                  throws
     */
    public function copyInto(
        string $table,
        iterable $rows,
        ?array $columns = null,
        ?string $from = null,
        ?string $to = null,
    ): int {
        $this->assertOpen();
        $this->assertIdentifier($table, 'table');
        foreach ($columns ?? [] as $column) {
            $this->assertIdentifier($column, 'column');
        }

        if (($from === null) !== ($to === null)) {
            throw new InvalidArgumentException('Pass both from: and to:, or neither.');
        }

        if ($from !== null && $to !== null) {
            $this->assertIdentifier($from, 'table');
            $this->assertIdentifier($to, 'table');
        }

        // An empty list names no column, so it is the same as none.
        if ($columns === []) {
            $columns = null;
        }

        $spool = CsvSpool::create();

        try {
            $keyed = false;
            $width = 0;
            $properties = [];
            $dateFields = [];
            // The pair of a REL table, until a date key makes its key types matter.
            $pair = null;
            foreach ($rows as $row) {
                $number = $spool->rows() + 1;
                // The first row settles the shape and the column list, so every later row is
                // checked against it rather than silently writing fields in a different order.
                if ($number === 1) {
                    $keyed = $this->isKeyed($row, $number);
                    $width = \count($row);
                    if ($keyed) {
                        $columns ??= $this->columnsOf($row);
                    }
                    // Read before the first value is written: it depends on the column type.
                    $properties = $this->propertiesOf($table);
                    $dateFields = $this->dateFields($properties, $columns);
                    if ($this->keyCount($properties) !== 0) {
                        $pair = $this->pairOf($table, $from, $to);
                    } elseif ($from !== null) {
                        throw new InvalidArgumentException(\sprintf(
                            'Table "%s" is a node table. Do not pass from: and to:.',
                            $table,
                        ));
                    }
                } elseif ($this->isKeyed($row, $number) !== $keyed) {
                    throw new InvalidArgumentException(\sprintf(
                        'Row %d is %s, but the first row is %s. Every row must have the same shape.',
                        $number,
                        $keyed ? 'positional' : 'keyed',
                        $keyed ? 'keyed' : 'positional',
                    ));
                } elseif (!$keyed && \count($row) !== $width) {
                    throw new InvalidArgumentException(\sprintf(
                        'Row %d has %d values but %d were expected, as in the first row.',
                        $number,
                        \count($row),
                        $width,
                    ));
                }

                $values = $keyed ? $this->orderRow($row, $columns ?? [], $number) : array_values($row);
                // Keyed rows cannot carry the keys of a REL table, so only positions have them.
                if ($pair !== null && !$keyed
                    && (($values[0] ?? null) instanceof \DateTimeInterface
                        || ($values[1] ?? null) instanceof \DateTimeInterface)
                ) {
                    $dateFields += $this->dateKeys($pair);
                    $pair = null;
                }

                $spool->writeRow($values, $dateFields);
            }

            $spool->close();

            if ($spool->rows() === 0) {
                return 0;
            }

            $this->assertFitsTable(
                $table,
                $properties,
                $columns,
                $keyed,
                $keyed ? \count($columns ?? []) : $width,
                $spool->emptyStrings(),
            );

            return $this->copyFromFile($table, $columns ?? [], $spool, $from, $to);
        } finally {
            $spool->discard();
        }
    }

    /**
     * The table is read on every copy, so a schema change is never missed.
     *
     * @return list<array{name: string, type: string}> with a "primary key" entry for a node table
     */
    private function propertiesOf(string $table): array
    {
        $result = $this->query(\sprintf("CALL table_info('%s') RETURN *", $table));
        try {
            /** @var list<array{name: string, type: string}> */
            return $result->fetchAll();
        } finally {
            $result->close();
        }
    }

    /**
     * The pair of a REL table that the rows go into: the one that is named, or else the only one.
     * liblbug ignores the letter case of the two names, so this does too.
     *
     * @return array<string, string> the show_connection() row of the pair
     */
    private function pairOf(string $table, ?string $from, ?string $to): array
    {
        $result = $this->query(\sprintf("CALL show_connection('%s') RETURN *", $table));
        try {
            /** @var list<array<string, string>> $pairs */
            $pairs = $result->fetchAll();
        } finally {
            $result->close();
        }

        if ($from === null || $to === null) {
            if (\count($pairs) === 1) {
                return $pairs[0];
            }

            $problem = 'several FROM/TO pairs. Pass from: and to:.';
        } else {
            foreach ($pairs as $pair) {
                if (strcasecmp($pair['source table name'], $from) === 0
                    && strcasecmp($pair['destination table name'], $to) === 0
                ) {
                    return $pair;
                }
            }

            $problem = \sprintf('no pair %s to %s.', $from, $to);
        }

        throw new InvalidArgumentException(\sprintf(
            'Table "%s" has %s Pairs: %s.',
            $table,
            $problem,
            implode(', ', array_map(
                static fn(array $pair): string => $pair['source table name'] . ' to ' . $pair['destination table name'],
                $pairs,
            )),
        ));
    }

    /**
     * @param array<string, string> $pair a show_connection() row
     *
     * @return array<int, true> the positions of the FROM and TO keys that are a DATE
     */
    private function dateKeys(array $pair): array
    {
        $types = [];
        $fields = [];
        foreach (['source', 'destination'] as $position => $end) {
            $table = $pair[$end . ' table name'];
            // The name comes from the catalog, so assertIdentifier() has not seen it.
            $types[$table] ??= array_column($this->propertiesOf(addcslashes($table, "'\\")), 'type', 'name');
            if (($types[$table][$pair[$end . ' table primary key']] ?? null) === 'DATE') {
                $fields[$position] = true;
            }
        }

        return $fields;
    }

    /**
     * Only the properties of a node table say whether they are the primary key. A REL row
     * starts with the FROM and TO keys, which are not properties.
     *
     * @param list<array{name: string, type: string}> $properties
     */
    private function keyCount(array $properties): int
    {
        return \array_key_exists('primary key', $properties[0] ?? []) ? 0 : 2;
    }

    /**
     * Without a column list liblbug takes a value for every property but the SERIAL ones.
     *
     * @param list<array{name: string, type: string}> $properties
     *
     * @return list<string>
     */
    private function copiedColumns(array $properties): array
    {
        $types = array_column($properties, 'type', 'name');

        return array_keys(array_filter($types, static fn(string $type): bool => $type !== 'SERIAL'));
    }

    /**
     * @param list<array{name: string, type: string}> $properties
     * @param list<string>|null                       $columns
     *
     * @return array<int, true> field positions that go into a DATE column
     */
    private function dateFields(array $properties, ?array $columns): array
    {
        $types = array_column($properties, 'type', 'name');
        $keys = $this->keyCount($properties);

        $fields = [];
        foreach ($columns ?? $this->copiedColumns($properties) as $position => $column) {
            if (($types[$column] ?? null) === 'DATE') {
                $fields[$keys + $position] = true;
            }
        }

        return $fields;
    }

    /**
     * Checks the batch against the table before COPY, because liblbug does not refuse all that
     * does not fit: it stores NULL for a column named in another letter case, ignores one
     * extra empty field, and stores NULL for an empty string outside a STRING column.
     *
     * @param list<array{name: string, type: string}> $properties   of the table
     * @param list<string>|null                       $columns      the column list of the COPY, if it has one
     * @param int                                     $width        values in every row
     * @param array<int, int>                         $emptyStrings field position => first row with one there
     */
    private function assertFitsTable(
        string $table,
        array $properties,
        ?array $columns,
        bool $keyed,
        int $width,
        array $emptyStrings,
    ): void {
        $keys = $this->keyCount($properties);

        $types = array_column($properties, 'type', 'name');
        foreach ($columns ?? [] as $column) {
            $this->assertColumnOf($table, $column, array_column($properties, 'name'));
        }

        $columns ??= $this->copiedColumns($properties);

        $expected = $keys + \count($columns);
        if ($width !== $expected) {
            throw new InvalidArgumentException(\sprintf(
                'Row 1 has %d values but table "%s" takes %d here: %s.%s',
                $width,
                $table,
                $expected,
                implode(', ', [...($keys === 0 ? [] : ['FROM key', 'TO key']), ...$columns]) ?: 'none',
                $keyed && $keys !== 0 ? ' Keyed rows cannot carry the keys of a REL table: use positional rows.' : '',
            ));
        }

        foreach ($emptyStrings as $position => $row) {
            // An empty FROM or TO key is found in a STRING key and fails the copy otherwise.
            if ($position < $keys) {
                continue;
            }

            $column = $columns[$position - $keys];
            if ($types[$column] !== 'STRING') {
                throw new TypeException(\sprintf(
                    'Row %d, column "%s": cannot copy an empty string into %s, liblbug would store NULL. '
                    . 'Pass null if that is what you mean, or insert this row with CREATE and parameters.',
                    $row,
                    $column,
                    $types[$column],
                ));
            }
        }
    }

    /**
     * @param list<string> $names the columns of the table
     */
    private function assertColumnOf(string $table, string $column, array $names): void
    {
        if (\in_array($column, $names, true)) {
            return;
        }

        foreach ($names as $name) {
            if (strcasecmp($name, $column) === 0) {
                throw new InvalidArgumentException(\sprintf(
                    'Write column "%s" as "%s". In another letter case liblbug stores NULL.',
                    $column,
                    $name,
                ));
            }
        }

        throw new InvalidArgumentException(\sprintf(
            'Table "%s" has no column "%s". Its columns: %s.',
            $table,
            $column,
            implode(', ', $names),
        ));
    }

    /**
     * @param list<string> $columns
     */
    private function copyFromFile(
        string $table,
        array $columns,
        CsvSpool $spool,
        ?string $from,
        ?string $to,
    ): int {
        // Quoted, so that a reserved word or a space is a name too; assertIdentifier() refuses
        // a backtick, so a name cannot end the quoting.
        $target = \sprintf('`%s`', $table);
        if ($columns !== []) {
            $target .= \sprintf(' (`%s`)', implode('`, `', $columns));
        }

        // file_format is explicit because liblbug otherwise infers it from the extension, and
        // a temporary file has none. Serial reads only when a value carried a newline: the
        // parallel CSV reader rejects those, and disabling it always would cost throughput.
        $options = ["file_format='csv'", CsvSpool::DIALECT];
        if ($spool->needsSerialRead()) {
            $options[] = 'parallel=false';
        }

        // assertIdentifier() refuses a quote and a backslash in both names.
        if ($from !== null) {
            $options[] = \sprintf("from='%s', to='%s'", $from, $to);
        }

        // The temporary directory is the caller's choice, so the path can hold what ends or
        // escapes a Cypher string literal. Cypher escapes with a backslash, not by doubling.
        $path = str_replace(['\\', "'"], ['\\\\', "\\'"], $spool->path);
        $result = $this->copyQuery(
            \sprintf("COPY %s FROM '%s' (%s)", $target, $path, implode(', ', $options)),
            [$path, $spool->path],
        );

        // liblbug answers with "N tuples have been copied to the T table."; its count is
        // authoritative, and the spooled count is the fallback if the wording ever changes.
        try {
            $reported = $result->fetchOne();
            if (\is_string($reported) && preg_match('/^(\d+) tuple/', $reported, $match) === 1) {
                return (int) $match[1];
            }

            return $spool->rows();
        } finally {
            $result->close();
        }
    }

    /**
     * Runs the COPY with the name of the temporary file taken out of its error: the file is an
     * internal detail, and it is gone when the caller reads the message. The error is rewritten
     * before the transaction notes it, so no later refusal carries the original.
     *
     * @param list<string> $paths every spelling of the file name that is in $cypher or an error
     */
    private function copyQuery(string $cypher, array $paths): QueryResult
    {
        $shown = str_replace($paths, '<copyInto rows>', $cypher);
        $this->transaction->assertUsable($shown);

        $handle = $this->transaction->watch(function () use ($cypher, $shown, $paths): Handle {
            try {
                return $this->connector->query($this->handle, $cypher);
            } catch (QueryException $e) {
                $message = str_replace($paths, '<copyInto rows>', $e->getMessage());
            }

            // Not chained: the previous exception would still show the file name.
            throw new QueryException($message, $shown);
        });

        return new QueryResult($this->connector, $handle, $shown, owner: $this);
    }

    /**
     * True for a row keyed by column names, false for a positional one. A row with both
     * kinds of key is neither.
     *
     * @param array<array-key, mixed> $row
     */
    private function isKeyed(array $row, int $number): bool
    {
        $names = \count(array_filter(array_keys($row), \is_string(...)));
        if ($names !== 0 && $names !== \count($row)) {
            throw new InvalidArgumentException(\sprintf(
                'Row %d mixes column names and positions. Use one or the other.',
                $number,
            ));
        }

        return $names !== 0;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return list<string>
     */
    private function columnsOf(array $row): array
    {
        $names = [];
        foreach (array_keys($row) as $key) {
            $key = (string) $key;
            $this->assertIdentifier($key, 'column');
            $names[] = $key;
        }

        return $names;
    }

    /**
     * @param array<array-key, mixed> $row    keyed by column names
     * @param list<string>            $columns
     *
     * @return list<mixed>
     */
    private function orderRow(array $row, array $columns, int $number): array
    {
        $ordered = [];
        foreach ($columns as $column) {
            if (!\array_key_exists($column, $row)) {
                throw new InvalidArgumentException(\sprintf(
                    'Row %d has no "%s" column. Every row must carry the same columns as the first (%s).',
                    $number,
                    $column,
                    implode(', ', $columns),
                ));
            }

            $ordered[] = $row[$column];
        }

        if (\count($row) !== \count($columns)) {
            throw new InvalidArgumentException(\sprintf(
                'Row %d has %d columns but %d were expected (%s). Extra columns would be copied into the wrong place.',
                $number,
                \count($row),
                \count($columns),
                implode(', ', $columns),
            ));
        }

        return $ordered;
    }

    /**
     * Table and column names go into the statements as text: inside backticks in COPY and
     * inside a string literal in table_info(). What could end either one is refused.
     */
    private function assertIdentifier(string $name, string $kind): void
    {
        if (preg_match('/^[^`\'"\\\\\p{Cc}]+$/Du', $name) !== 1) {
            throw new InvalidArgumentException(\sprintf(
                'Not a usable %s name for a copy: "%s". Expected UTF-8 text that is not empty and has no backtick, quote, backslash or control character.',
                $kind,
                $name,
            ));
        }
    }

    /**
     * @param int $threads 0 lets liblbug decide
     *
     * @throws ConnectionException      if the connection is closed
     * @throws InvalidArgumentException if the count is negative
     * @throws ConnectorException       if liblbug refuses it
     */
    public function setMaxThreads(int $threads): self
    {
        $this->assertOpen();
        self::assertNotNegative('thread count', $threads);
        $this->connector->setMaxThreads($this->handle, $threads);

        return $this;
    }

    /**
     * @throws ConnectionException      if the connection is closed
     * @throws InvalidArgumentException if the timeout is negative
     * @throws ConnectorException       if liblbug refuses it
     */
    public function setQueryTimeout(int $timeoutMs): self
    {
        $this->assertOpen();
        self::assertNotNegative('query timeout', $timeoutMs);
        $this->connector->setQueryTimeout($this->handle, $timeoutMs);

        return $this;
    }

    /**
     * Aborts whatever query is running on this connection.
     *
     * @throws ConnectionException if the connection is closed
     */
    public function interrupt(): void
    {
        $this->assertOpen();
        $this->connector->interrupt($this->handle);
    }

    public function database(): Database
    {
        return $this->database;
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

        foreach ($this->statements as $statement => $_) {
            $statement->close();
        }

        $this->statementCache = [];

        $this->connector->closeConnection($this->handle);
    }

    public function __destruct()
    {
        $this->close();
    }

    /** liblbug takes these as uint64_t, so a negative int would wrap to a huge value. */
    private static function assertNotNegative(string $setting, int $value): void
    {
        if ($value < 0) {
            throw new InvalidArgumentException("The {$setting} cannot be negative, got {$value}.");
        }
    }

    /** liblbug takes the text as a C string, so it would run only what is before the NUL. */
    private function assertNoNulByte(string $cypher): void
    {
        if (str_contains($cypher, "\0")) {
            throw new InvalidArgumentException(
                'Cannot run a query text with a NUL byte: liblbug would cut it there.',
            );
        }
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new ConnectionException('This connection is closed.');
        }
    }
}
