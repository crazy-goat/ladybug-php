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

    /** @var list<DataType>|null column types of a result handle, read once on the first fetch */
    public ?array $columnTypes = null;

    public function __construct(
        private readonly string $kind,
        private readonly CData $data,
        /** Retained solely to pin parent memory (e.g. a result keeps its connection alive). */
        private readonly ?Handle $parent = null,
    ) {}

    public function kind(): string
    {
        return $this->kind;
    }

    public function isOpen(): bool
    {
        return $this->open && (!$this->parent instanceof Handle || $this->parent->isOpen());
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

        if ($this->parent instanceof Handle && !$this->parent->isOpen()) {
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
     * Marks the handle closed and hands out its struct for the destroy call, also when the
     * parent is already closed and data() would refuse. Null if it was already closed.
     *
     * @internal for FfiConnector only; only for a child that liblbug can free after its parent
     */
    public function release(): ?CData
    {
        return $this->markClosed() ? $this->data : null;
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
