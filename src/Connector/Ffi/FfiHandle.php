<?php

declare(strict_types=1);

namespace Ladybug\Connector\Ffi;

use FFI\CData;
use Ladybug\Connector\Handle;
use Ladybug\Exception\ConnectionException;
use Ladybug\Exception\ConnectorException;
use Ladybug\Type\DataType;

/**
 * Wraps an owned FFI struct. Holding the CData here is what keeps the memory alive:
 * once this object is collected, PHP frees the struct, so a handle must outlive every
 * C-side use of the pointer inside it.
 *
 * @internal produced and consumed by FfiConnector only
 */
final class FfiHandle implements Handle
{
    private bool $open = true;

    private bool $destroyed = false;

    /** @var \WeakMap<self, true>|null weak, so a child that is dropped leaves no entry behind */
    private ?\WeakMap $children = null;

    public readonly FfiGuard $guard;

    /** On a later result of a multi-statement chain: the first one, which owns its memory. */
    private ?self $head = null;

    /** On the first result of a chain: how many of the later ones are not destroyed yet. */
    private int $successors = 0;

    /** @var list<DataType>|null column types of a result handle, read once on the first fetch */
    public ?array $columnTypes = null;

    public function __construct(
        private readonly string $kind,
        private readonly CData $data,
        /** Retained solely to pin parent memory (e.g. a result keeps its connection alive). */
        private readonly ?self $parent = null,
    ) {
        $this->guard = $parent instanceof self ? $parent->guard : new FfiGuard();
        if ($parent instanceof self) {
            $parent->children ??= new \WeakMap();
            $parent->children[$this] = true;
        }
    }

    /** @internal makes this result a later one of the chain that $previous belongs to */
    public function follow(self $previous): void
    {
        $this->head = $previous->head ?? $previous;
        ++$this->head->successors;
    }

    /** @internal a closed first result must stay until the later ones are destroyed */
    public function hasSuccessors(): bool
    {
        return $this->successors > 0;
    }

    /**
     * To call once, after this handle is destroyed.
     *
     * @internal returns the closed first result of the chain if it waited for this one only
     */
    public function leaveChain(): ?self
    {
        $head = $this->head;
        $this->head = null;

        return $head instanceof self && --$head->successors === 0 && !$head->open ? $head : null;
    }

    /**
     * The live children, the newest first: a later result of a multi-statement chain goes
     * before the first one, which owns its memory.
     *
     * @internal for FfiConnector only
     *
     * @return list<self>
     */
    public function children(): array
    {
        $children = [];
        foreach ($this->children ?? [] as $child => $_) {
            $children[] = $child;
        }

        return array_reverse($children);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function isOpen(): bool
    {
        return $this->open && (!$this->parent instanceof self || $this->parent->isOpen());
    }

    public function parent(): ?Handle
    {
        return $this->parent;
    }

    /** @internal for FfiConnector only */
    public function data(): CData
    {
        if (!$this->open) {
            throw new ConnectorException("This {$this->kind} handle is already closed.");
        }

        if ($this->parent instanceof self && !$this->parent->isOpen()) {
            // A connection that is still open itself went away with its database.
            $reason = $this->parent->kind() === 'connection' && !$this->parent->open
                ? 'its connection was closed'
                : 'the database it belongs to was closed';
            $message = "This {$this->kind} handle is unusable: {$reason}.";

            // Same class as the extension connector: it is a connection error for a statement or a result.
            throw $this->parent->kind() === 'connection'
                ? new ConnectionException($message)
                : new ConnectorException($message);
        }

        return $this->data;
    }

    /**
     * Hands out the struct for the one destroy call, also after data() started to refuse.
     * Null if it was handed out before.
     *
     * @internal for FfiConnector only
     */
    public function takeForDestroy(): ?CData
    {
        if ($this->destroyed) {
            return null;
        }

        $this->destroyed = true;

        return $this->data;
    }

    /** @internal returns false if it was already closed, so callers can skip the C call */
    public function markClosed(): bool
    {
        if (!$this->open) {
            return false;
        }

        $this->open = false;

        return true;
    }
}
