<?php

declare(strict_types=1);

namespace Ladybug;

use Ladybug\Connector\Connector;
use Ladybug\Connector\Handle;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;

/**
 * A parsed and planned query, reusable across executions with different parameters.
 * Obtained from Connection::prepare(), which caches them, so re-preparing the same
 * Cypher text is free.
 */
final class PreparedStatement
{
    private bool $closed = false;

    /**
     * Every name bound by an earlier execution. liblbug keeps a binding until it is
     * overwritten, so these decide whether the handle can be reused as it is.
     *
     * @var array<array-key, true>
     */
    private array $boundNames = [];

    /** @internal use Connection::prepare() */
    public function __construct(
        private readonly Connector $connector,
        private Handle $handle,
        private readonly Handle $connection,
        public readonly string $cypher,
        /** Kept so the connection outlives this statement; see QueryResult::$owner. */
        private readonly ?object $owner = null,  // @phpstan-ignore property.onlyWritten
        private readonly TransactionState $transaction = new TransactionState(),
    ) {}

    /** A clone would share the native handle. */
    private function __clone() {}

    /**
     * Every execution sees only the parameters passed to it, exactly like a freshly prepared
     * statement: a parameter bound by an earlier execution and omitted now fails with
     * liblbug's "Parameter ... not found." instead of silently reusing the old value.
     *
     * An exception from __toString() of a Stringable parameter passes through.
     *
     * @param array<array-key, mixed> $parameters keyed without the leading '$'
     *
     * @throws QueryException           if the statement is closed (also by its connection), if liblbug
     *                                  refuses the execution, if a parameter has a type that cannot be
     *                                  bound, or if the transaction() of its connection failed
     * @throws InvalidArgumentException on a parameter name with a NUL byte
     * @throws TypeException            on a string or Stringable value with a NUL byte, and on a
     *                                  DateInterval from createFromDateString(), not initialised by
     *                                  its constructor, or out of the range of INTERVAL
     */
    public function execute(array $parameters = []): QueryResult
    {
        if ($this->closed) {
            throw new QueryException('This prepared statement is closed.', $this->cypher);
        }

        // A value can be a reference to a variable of the caller. This copy has none: nothing
        // here writes into that variable, and the result and the exception keep what was sent.
        $parameters = array_map(static fn(mixed $value): mixed => $value, $parameters);

        $this->transaction->assertUsable($this->cypher, $parameters);

        // Before anything changes: a refused call leaves the statement as it was.
        $bound = $this->asCStrings($parameters);

        if (array_diff_key($this->boundNames, $parameters) !== []) {
            // liblbug cannot unbind a parameter, so start over from a fresh handle. Prepare
            // first: if that fails, the old handle is still intact.
            $fresh = $this->transaction->watch(
                fn(): Handle => $this->connector->prepare($this->connection, $this->cypher),
            );
            $this->connector->closeStatement($this->handle);
            $this->handle = $fresh;
            $this->boundNames = [];
        }

        // Recorded before execution: a failed bind or query can leave some names bound too.
        $this->boundNames += array_fill_keys(array_keys($parameters), true);

        $result = $this->transaction->watch(function () use ($bound, $parameters): Handle {
            try {
                return $this->connector->execute($this->connection, $this->handle, $bound);
            } catch (QueryException $e) {
                // The connectors report an execution failure without the statement text, which
                // only this object holds. Done here once so both connectors behave the same.
                throw $e->cypher === null
                    ? new QueryException($e->getMessage(), $this->cypher, $parameters)
                    : $e;
            }
        });

        return new QueryResult(
            $this->connector,
            $result,
            $this->cypher,
            $parameters,
            $this,
        );
    }

    /**
     * Turns the values into what the connector binds. A date is converted to UTC.
     * A DateInterval stays as it is: the connector binds it.
     *
     * liblbug takes names and strings as C strings and would cut them at the first NUL, so
     * that is refused here, for both connectors. A Stringable is converted here too, so that
     * the string which was checked is the one which is bound.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @return array<array-key, mixed>
     */
    private function asCStrings(array $parameters): array
    {
        foreach ($parameters as $name => $value) {
            if (str_contains((string) $name, "\0")) {
                throw new InvalidArgumentException(
                    'Cannot bind a parameter name with a NUL byte: liblbug would cut it there.',
                );
            }

            // A date that is also Stringable is bound as a date, not as its string.
            if ($value instanceof \DateTimeInterface) {
                $parameters[$name] = Utc::of($value);
            } elseif ($value instanceof \Stringable && !$value instanceof \DateInterval) {
                $parameters[$name] = $value = (string) $value;
            }

            if (\is_string($value) && str_contains($value, "\0")) {
                throw new TypeException(\sprintf(
                    'Cannot bind $%s: a string with a NUL byte, liblbug cannot read it back unchanged.',
                    $name,
                ));
            }
        }

        return $parameters;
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
        $this->connector->closeStatement($this->handle);
    }

    public function __destruct()
    {
        $this->close();
    }
}
