<?php

declare(strict_types=1);

namespace Ladybug\Tests\Fake;

/** The lowest-priority backend, counting how often its availability is checked. */
final class ProbeSpyConnector extends FakeConnector
{
    public static int $probes = 0;

    public static function isAvailable(): bool
    {
        ++self::$probes;

        return true;
    }

    public static function priority(): int
    {
        return 1;
    }
}
