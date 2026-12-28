<?php

declare(strict_types=1);

namespace Ladybug;

use Ladybug\Connector\Connector;
use Ladybug\Connector\Handle;
use Ladybug\Exception\ConnectionException;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\LadybugException;
use Ladybug\Exception\QueryException;
use Ladybug\Type\DataType;

/**
 * The rows produced by one statement.
 *
 * Results stream: iterating pulls one row at a time from liblbug, so a query returning
 * millions of rows costs one row of memory. fetchAll() opts into materialising everything.
 *
 *     foreach ($conn->query('MATCH (p:Person) RETURN p.name, p.age') as $row) {
 *         echo $row['p.name'], ' ', $row['p.age'], PHP_EOL;
 *     }
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 */
final class QueryResult implements \IteratorAggregate, \Countable, \Stringable
{
    /** @var list<string>|null */
    private ?array $columnNames = null;

    /** @var list<string>|null */
    private ?array $uniqueColumnNames = null;

    /** @var list<DataType>|null */
    private ?array $columnTypes = null;

    private bool $closed = false;

    private bool $consumed = false;

    /** True once nextResultSet() has returned a result. liblbug cannot return it again. */
    private bool $advanced = false;

    /**
     * The first result of a multi-statement chain, null on that result itself. Its C-side
     * result owns those of all the others, so it is released last. Every successor points
     * straight at it: links to the direct predecessor would make PHP destroy a long chain
     * recursively and overflow the C stack.
     */
    private ?self $head = null;

    /** On the head of a chain: how many of its successors are not released yet. */
    private int $unreleasedSuccessors = 0;

    /**
     * On the head of a chain: the result sets that readAhead() took from liblbug and that
     * nextResultSet() has not handed out yet.
     *
     * @var list<Handle>
     */
    private array $readAhead = [];

    /** @internal produced by Connection and PreparedStatement */
    public function __construct(
        private readonly Connector $connector,
        private readonly Handle $handle,
        public readonly ?string $cypher = null,
        /** @var array<array-key, mixed> */
        public readonly array $parameters = [],
        /**
         * The Connection (or PreparedStatement) this result came from. Held purely so PHP
         * refcounting keeps it alive: rows are read lazily, and a temporary owner —
         * `$db->connect()->query(...)` — would otherwise be destructed, and its C
         * connection closed, before the first row is fetched.
         */
        private readonly ?object $owner = null,  // @phpstan-ignore property.onlyWritten
    ) {}

    /** A clone would share the native handle. */
    private function __clone() {}

    // -- metadata ---------------------------------------------------------------------

    /**
     * @return list<string>
     *
     * @throws QueryException      if this result is closed
     * @throws ConnectionException if the connection of this result is closed
     */
    public function columnNames(): array
    {
        $this->assertOpen();

        return $this->columnNames ??= $this->connector->columnNames($this->handle);
    }

    /**
     * @return list<DataType>
     *
     * @throws QueryException      if this result is closed
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if the type of a column cannot be read
     */
    public function columnTypes(): array
    {
        $this->assertOpen();

        return $this->columnTypes ??= $this->connector->columnTypes($this->handle);
    }

    /**
     * The number of rows the statement produced.
     *
     * @throws QueryException      if this result is closed, or the number does not fit in a PHP int
     * @throws ConnectionException if the connection of this result is closed
     */
    public function count(): int
    {
        $this->assertOpen();

        $count = $this->connector->rowCount($this->handle);
        if ($count < 0) {
            throw new QueryException('The row count does not fit in a PHP int.', $this->cypher);
        }

        return $count;
    }

    /**
     * @return array{compilingTimeMs: float, executionTimeMs: float}
     *
     * @throws QueryException      if this result is closed
     * @throws ConnectionException if the connection of this result is closed
     */
    public function summary(): array
    {
        $this->assertOpen();

        return $this->connector->summary($this->handle);
    }

    // -- fetching ---------------------------------------------------------------------

    /**
     * The next row keyed by column name, or null at the end.
     *
     * Duplicate column names (`RETURN p.name, p.name`) would collide, so repeats get a
     * "#2", "#3" suffix, skipping any that is a real column name. Use fetchNumeric() when you
     * need the raw positions.
     *
     * @return array<string, mixed>|null
     *
     * @throws QueryException      if this result is closed or the next row cannot be read
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function fetchRow(): ?array
    {
        $row = $this->fetchNumeric();
        if ($row === null) {
            return null;
        }

        return array_combine($this->uniqueColumnNames(), $row);
    }

    /**
     * The next row as a positional list, or null at the end.
     *
     * @return list<mixed>|null
     *
     * @throws QueryException      if this result is closed or the next row cannot be read
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function fetchNumeric(): ?array
    {
        $this->assertOpen();
        $row = $this->connector->fetch($this->handle);
        if ($row === null) {
            $this->consumed = true;
        }

        return $row;
    }

    /**
     * The first column of the next row — for queries that return a single value.
     *
     *     $count = $conn->query('MATCH (p:Person) RETURN count(*)')->fetchOne();
     *
     * @throws QueryException      if this result is closed or the next row cannot be read
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function fetchOne(): mixed
    {
        return $this->fetchNumeric()[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>> every remaining row, keyed by column name
     *
     * @throws QueryException      if this result is closed or the next row cannot be read
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function fetchAll(): array
    {
        $names = $this->uniqueColumnNames();
        $rows = [];
        while (($row = $this->fetchNumeric()) !== null) {
            $rows[] = array_combine($names, $row);
        }

        return $rows;
    }

    /**
     * Every remaining row, positionally.
     *
     * @return list<list<mixed>>
     *
     * @throws QueryException      if this result is closed or the next row cannot be read
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function fetchAllNumeric(): array
    {
        $rows = [];
        while (($row = $this->fetchNumeric()) !== null) {
            $rows[] = array_values($row);
        }

        return $rows;
    }

    /**
     * One column of every remaining row, flattened.
     *
     *     $names = $conn->query('MATCH (p:Person) RETURN p.name')->fetchColumn();
     *
     * @return list<mixed>
     *
     * @throws QueryException      as for fetchNumeric(), and on a column that the result does
     *                             not have
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function fetchColumn(int|string $column = 0): array
    {
        $index = \is_int($column) ? $column : $this->columnIndex($column);
        $values = [];
        while (($row = $this->fetchNumeric()) !== null) {
            if (!\array_key_exists($index, $row)) {
                throw new QueryException(\sprintf(
                    'Column %s is out of range; the result has %d column(s): %s.',
                    var_export($column, true),
                    \count($row),
                    implode(', ', $this->uniqueColumnNames()),
                ), $this->cypher);
            }

            $values[] = $row[$index];
        }

        return $values;
    }

    /**
     * All rows keyed by one column — the shape you want for lookup tables.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws QueryException      as for fetchNumeric(), on a column that the result does not
     *                             have, or on a key that is not an int or a string
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function fetchAllKeyedBy(int|string $column): array
    {
        $names = $this->uniqueColumnNames();
        $index = \is_int($column) ? $column : $this->columnIndex($column);

        $rows = [];
        while (($row = $this->fetchNumeric()) !== null) {
            if (!\array_key_exists($index, $row)) {
                throw new QueryException(
                    \sprintf('Column %s is out of range.', var_export($column, true)),
                    $this->cypher,
                );
            }

            $key = $row[$index];
            if (!\is_int($key) && !\is_string($key)) {
                throw new QueryException(\sprintf(
                    'Cannot key rows by column %s: values of type %s are not usable as array keys.',
                    var_export($column, true),
                    get_debug_type($key),
                ), $this->cypher);
            }

            $rows[$key] = array_combine($names, $row);
        }

        return $rows;
    }

    /**
     * The remaining rows, one at a time. The cursor only moves forward, so a second foreach
     * yields no rows; call reset() first. reset() inside the loop moves the cursor to the first
     * row, and the loop continues from there.
     *
     * @return \Generator<int, array<string, mixed>>
     *
     * @throws QueryException      during the iteration, as for fetchNumeric()
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function getIterator(): \Generator
    {
        $names = $this->uniqueColumnNames();
        $index = 0;
        while (($row = $this->fetchNumeric()) !== null) {
            yield $index++ => array_combine($names, $row);
        }
    }

    /**
     * Rewinds the cursor so the rows can be read again.
     *
     * @throws QueryException      if this result is closed
     * @throws ConnectionException if the connection of this result is closed
     */
    public function reset(): self
    {
        $this->assertOpen();
        $this->connector->rewind($this->handle);
        $this->consumed = false;

        return $this;
    }

    /** True once fetching has hit the end of the rows. */
    public function isConsumed(): bool
    {
        return $this->consumed;
    }

    /**
     * The next result when several statements were sent in one call, else null. One result
     * gives its next result only once: call this on the result that it returned.
     *
     * @throws QueryException      if this result is closed, if it already returned its next
     *                             result, or if the next statement failed
     * @throws ConnectionException if the connection of this result is closed
     */
    public function nextResultSet(): ?self
    {
        $this->assertOpen();
        if ($this->advanced) {
            throw new QueryException(
                'nextResultSet() was already called on this result. Call it on the result that it returned.',
                $this->cypher,
            );
        }

        $head = $this->head ?? $this;
        if ($head->readAhead === []) {
            $next = $this->advance($this->handle);
        } else {
            // No liblbug call is left to make, but a closed connection must still be refused.
            $this->connector->rowCount($this->handle);
            $next = array_shift($head->readAhead);
        }

        if (!$next instanceof Handle) {
            return null;
        }

        $successor = new self($this->connector, $next, $this->cypher, owner: $this->owner);
        $successor->head = $this->head ?? $this;
        ++$successor->head->unreleasedSuccessors;
        $this->advanced = true;

        return $successor;
    }

    /**
     * Takes every further result set from liblbug now, so that the error of a failed statement
     * is thrown here. nextResultSet() hands the sets out as usual.
     *
     * @internal for Connection, on a result which has no successor yet
     *
     * @throws QueryException if a later statement failed
     */
    public function readAhead(): void
    {
        $handle = $this->handle;
        while (($handle = $this->advance($handle)) instanceof Handle) {
            $this->readAhead[] = $handle;
        }
    }

    private function advance(Handle $handle): ?Handle
    {
        try {
            return $this->connector->nextResultSet($handle);
        } catch (QueryException $e) {
            // A later statement of the chain failed; the connectors cannot name its text.
            throw $e->cypher === null
                ? new QueryException($e->getMessage(), $this->cypher, $e->parameters)
                : $e;
        }
    }

    /**
     * The column names and all rows as a text table, for debugging. The cursor does not move:
     * liblbug cannot tell its position and only reads forward, so a cast reads the result two
     * times.
     *
     * @throws QueryException      as for fetchNumeric() and count()
     * @throws ConnectionException if the connection of this result is closed
     * @throws ConnectorException  if a value cannot be converted to PHP
     */
    public function __toString(): string
    {
        $lines = [implode(' | ', $this->columnNames())];
        // The rows that are left tell where the cursor is, at no cost for an ordinary fetch.
        $consumed = $this->consumed;
        $rows = $this->count();
        $left = $this->pass($rows);
        $this->reset();
        try {
            foreach ($this as $row) {
                $lines[] = implode(' | ', array_map(
                    static fn(mixed $v): string => match (true) {
                        $v === null => 'NULL',
                        \is_bool($v) => $v ? 'true' : 'false',
                        \is_scalar($v), $v instanceof \Stringable => (string) $v,
                        default => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: get_debug_type($v),
                    },
                    $row,
                ));
            }
        } finally {
            $this->reset();
            $this->pass($rows - $left);
            $this->consumed = $consumed;
        }

        return implode("\n", $lines);
    }

    /** Moves the cursor forward by at most $limit rows and returns how many it passed. */
    private function pass(int $limit): int
    {
        for ($passed = 0; $passed < $limit; ++$passed) {
            try {
                if ($this->connector->fetch($this->handle) === null) {
                    break;
                }
            } catch (LadybugException) {
                // A row that fails to convert also moves the cursor; printing it reports the error.
            }
        }

        return $passed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        /* Freeing the C-side result of a chain's head frees all the others with it, so its
         * release waits for them; the last one to be released triggers it. */
        if ($this->unreleasedSuccessors === 0) {
            $this->release();
        }
    }

    /** Called exactly once: by close(), or by the last successor if close() had to wait. */
    private function release(): void
    {
        foreach ($this->readAhead as $handle) {
            $this->connector->closeResult($handle);
        }
        $this->readAhead = [];
        $this->connector->closeResult($this->handle);

        $head = $this->head;
        if ($head instanceof self && --$head->unreleasedSuccessors === 0 && $head->closed) {
            $head->release();
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return list<string> */
    private function uniqueColumnNames(): array
    {
        if ($this->uniqueColumnNames !== null) {
            return $this->uniqueColumnNames;
        }

        $columns = $this->columnNames();
        $real = array_fill_keys($columns, true);
        $last = []; // per name, the highest number tried so far
        $names = [];
        foreach ($columns as $name) {
            if (!isset($last[$name])) {
                $last[$name] = 1;
                $names[] = $name;

                continue;
            }

            // An alias can look like a suffix (`a#2`); two different names never yield the same one.
            do {
                $unique = $name . '#' . ++$last[$name];
            } while (isset($real[$unique]));

            $names[] = $unique;
        }

        return $this->uniqueColumnNames = $names;
    }

    private function columnIndex(string $name): int
    {
        $this->assertOpen();
        $names = $this->uniqueColumnNames();
        $index = array_search($name, $names, true);
        if ($index === false) {
            throw new QueryException(\sprintf(
                'No column named "%s". The result has: %s.',
                $name,
                implode(', ', $names),
            ), $this->cypher);
        }

        return $index;
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new QueryException('This query result is closed.', $this->cypher);
        }
    }
}
