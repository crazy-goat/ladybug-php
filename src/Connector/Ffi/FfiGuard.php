<?php

declare(strict_types=1);

namespace Ladybug\Connector\Ffi;

/**
 * Shared by the handles of one database. PHP code can run while native memory is in use (a signal
 * handler, a destructor, an autoloader), so nothing is destroyed while a call holds the guard.
 *
 * @internal used by FfiConnector and FfiHandle only
 */
final class FfiGuard
{
    /** How many calls use native memory of the database right now. */
    public int $held = 0;

    /** @var list<FfiHandle> closed handles whose native memory is not destroyed yet */
    public array $closed = [];
}
