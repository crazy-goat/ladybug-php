<?php

declare(strict_types=1);

namespace Ladybug\Connector;

/**
 * The message of a failed database open, built in one place for both connectors.
 *
 * liblbug names the database by its resolved path: the working directory or HOME, then the given
 * path. The reason is rewritten so that it shows no more of the path than the caller gave. It does
 * not use getcwd(): in a thread-safe PHP that is not the working directory that liblbug sees.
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
            self::hideResolvedPath($path, $reason),
        );
    }

    private static function hideResolvedPath(string $path, string $reason): string
    {
        // The one message about a path such as "." that has no name of its own to look for.
        $reason = self::replace('~(?<=Database path cannot be a directory: )/[^\n]*~', $path, $reason);

        $segments = explode('/', $path);
        $absolute = str_starts_with($path, '/');

        // Lexical only, as liblbug does it: symbolic links stay, a trailing slash stays.
        $kept = [];
        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '' && $segment !== '.') {
                $kept[] = $segment;
            }
        }
        if ($kept === []) {
            return $reason;
        }
        if (!$absolute && $kept[0] === '~') {
            array_shift($kept);
        }

        $name = implode('/', $kept) . (\in_array(end($segments), ['', '.', '..'], true) ? '/' : '');
        if ($name === '' || $name === '/') {
            return $reason;
        }
        if ($absolute) {
            return str_replace('/' . $name, $path, $reason);
        }

        // An absolute path that ends with the name. The lookbehind leaves URLs alone.
        return self::replace('~(?<![^\s"\'(])/(?:[^\n]*/)?' . preg_quote($name, '~') . '~', $path, $reason);
    }

    private static function replace(string $pattern, string $path, string $reason): string
    {
        // A callback, so that "$1" or "\1" in a path stays as it is.
        return preg_replace_callback($pattern, static fn(): string => $path, $reason) ?? 'unknown';
    }
}
