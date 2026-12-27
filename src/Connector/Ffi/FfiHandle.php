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

    /**
     * How many fetch() calls read native memory right now. Static, not per database: it is on
     * the path of every row.
     */
    public static int $reading = 0;

    /** @var list<self> closed during a fetch(), destroyed after it */
    public static array $deferred = [];

    /** @var list<DataType>|null column types of a result handle, read once on the first fetch */
    public ?array $columnTypes = null;

    public function __construct(
        private readonly string $kind,
        private readonly CData $data,
        /** Retained solely to pin parent memory (e.g. a result keeps its connection alive). */
        private readonly ?self $parent = null,
    ) {
        if ($parent instanceof self) {
            $parent->children ??= new \WeakMap();
            $parent->children[$this] = true;
        }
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
