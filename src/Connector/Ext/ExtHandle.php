<?php

declare(strict_types=1);

namespace Ladybug\Connector\Ext;

use Ladybug\Connector\Handle;
use Ladybug\Exception\ConnectorException;
use Ladybug\Ext\Result as ExtResult;

/**
 * Wraps an opaque object handed out by the native extension. Unlike the FFI variant there
 * is no manual memory to pin: the extension's own object destructor frees the C resource
 * if we never close it explicitly.
 *
 * @internal produced and consumed by ExtConnector only
 */
final class ExtHandle implements Handle
{
    private bool $open = true;

    /**
     * The object of an open result handle, already narrowed, so that ExtConnector::fetch()
     * does not validate the handle again for each row. Null for every other handle.
     *
     * @internal read by ExtConnector only, written by this class only
     */
    public ?ExtResult $result = null;

    public function __construct(
        private readonly string $kind,
        private readonly object $object,
        private readonly ?Handle $parent = null,
    ) {
        if ($kind === 'result' && $object instanceof ExtResult) {
            $this->result = $object;
        }
    }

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

    /**
     * @internal for ExtConnector only
     *
     * The extension hands out one opaque class per kind; the caller knows which one it
     * asked for, so this is annotated loosely and narrowed at the call site.
     */
    public function object(): object
    {
        if (!$this->open) {
            throw new ConnectorException("This {$this->kind} handle is already closed.");
        }

        return $this->object;
    }

    /** @internal returns false if it was already closed */
    public function markClosed(): bool
    {
        if (!$this->open) {
            return false;
        }

        $this->open = false;
        $this->result = null;

        return true;
    }
}
