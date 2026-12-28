<?php

declare(strict_types=1);

namespace Ladybug\Tests\Fake;

use Ladybug\Exception\IncompatibleLibraryException;

/** A backend that looks usable and then refuses its liblbug, as FfiConnector does. */
final class IncompatibleConnector extends FakeConnector
{
    public const MESSAGE = 'liblbug 0.0.0 is not supported (fake).';

    public function __construct()
    {
        throw new IncompatibleLibraryException(self::MESSAGE);
    }

    public static function priority(): int
    {
        return 9000;
    }
}
