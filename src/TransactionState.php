<?php

declare(strict_types=1);

namespace Ladybug;

use Ladybug\Exception\QueryException;

/**
 * Whether the transaction() of one connection has failed, shared with its statements.
 *
 * liblbug rolls a transaction back on a binder or runtime error. Whatever ran after that
 * would be committed statement by statement, so it must not run at all.
 *
 * @internal
 */
final class TransactionState
{
    private bool $active = false;

    private ?QueryException $failure = null;

    public function begin(): void
    {
        $this->active = true;
    }

    /** Returns the error that failed the transaction, if one did. */
    public function end(): ?QueryException
    {
        $failure = $this->failure;
        $this->active = false;
        $this->failure = null;

        return $failure;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @param array<array-key, mixed> $parameters
     *
     * @throws QueryException if the transaction has failed
     */
    public function assertUsable(string $cypher, array $parameters = []): void
    {
        if ($this->failure instanceof QueryException) {
            throw $this->refusal($this->failure, $cypher, $parameters);
        }
    }

    /**
     * Runs a call into liblbug and notes its error. A QueryException that the library raises
     * on its own, such as for a closed result, must stay outside: nothing was rolled back.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    public function watch(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (QueryException $e) {
            if ($this->active) {
                $this->failure ??= $e;
            }

            throw $e;
        }
    }

    /** @param array<array-key, mixed> $parameters */
    public function refusal(QueryException $failure, ?string $cypher = null, array $parameters = []): QueryException
    {
        return new QueryException(
            'This transaction failed. Nothing else can run on this connection until transaction() ends.',
            $cypher,
            // A value can be a reference to a variable of the caller, and the exception
            // keeps what was sent.
            array_map(static fn(mixed $value): mixed => $value, $parameters),
            $failure,
        );
    }
}
