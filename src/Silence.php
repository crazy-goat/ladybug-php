<?php

declare(strict_types=1);

namespace Ladybug;

/**
 * Calls a function of PHP without its warnings. "@" is not enough: PHP still calls the handler of
 * set_error_handler(), which can throw. A handler that returns true also keeps error_get_last()
 * as it was.
 *
 * @internal
 */
final class Silence
{
    /**
     * @template T
     *
     * @param \Closure(): T $call
     * @param string        $warning gets the message of the last warning
     *
     * @return T
     */
    public static function call(\Closure $call, string &$warning = ''): mixed
    {
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
