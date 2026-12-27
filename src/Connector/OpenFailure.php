<?php

declare(strict_types=1);

namespace Ladybug\Connector;

/**
 * The message of a failed database open, the same for both connectors.
 *
 * @internal
 */
final class OpenFailure
{
    public static function message(string $path, string $reason): string
    {
        return \sprintf(
            'Could not open the database at "%s". Check the path is writable and not held by another process in read-write mode. Reason: %s',
            $path,
            $reason,
        );
    }
}
