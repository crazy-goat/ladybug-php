<?php

declare(strict_types=1);

namespace Ladybug;

use Ladybug\Exception\InvalidArgumentException;

/**
 * Refuses a database path that is too long for the file system. liblbug 0.24.1 does not return
 * an error for it: a C++ exception leaves its C API and the process stops.
 *
 * macOS counts a name in UTF-16 units and Linux counts it in bytes. Both count the whole path
 * in bytes.
 *
 * @internal
 */
final class PathLimit
{
    private const NAME_MAX = 255;

    /**
     * The length of ".wal.checkpoint", the longest suffix of a file whose too long name stops the
     * process. liblbug also makes ".checkpoint.intent.lock", but for that one it returns an error,
     * so a name that leaves no room for it still opens and writes.
     */
    private const SUFFIX = 15;

    /** @throws InvalidArgumentException if a name in the path, or the whole path, is too long */
    public static function check(string $path): void
    {
        if ($path === '' || $path === ':memory:') {
            return;
        }

        $full = self::expand($path);
        $names = explode('/', $full);
        $last = array_key_last($names);

        foreach ($names as $index => $name) {
            $limit = $index === $last ? self::NAME_MAX - self::SUFFIX : self::NAME_MAX;
            $unit = \PHP_OS_FAMILY === 'Darwin' ? 'UTF-16 units' : 'bytes';
            $length = \PHP_OS_FAMILY === 'Darwin' ? self::utf16Length($name) : \strlen($name);

            if ($length > $limit) {
                throw new InvalidArgumentException(\sprintf(
                    'Cannot open the database: %s in the path is %d %s long and the limit is %d.',
                    $index === $last ? 'the file name' : 'a directory name',
                    $length,
                    $unit,
                    $limit,
                ));
            }
        }

        // PHP_MAXPATHLEN is PATH_MAX, which includes the terminating NUL.
        $limit = \PHP_MAXPATHLEN - 1 - self::SUFFIX;
        if (\strlen($full) > $limit) {
            throw new InvalidArgumentException(\sprintf(
                'Cannot open the database: the full path is %d bytes long and the limit is %d.',
                \strlen($full),
                $limit,
            ));
        }
    }

    /**
     * The path that liblbug opens: "~" is the home directory, a relative path starts at the
     * working directory, and ".", ".." and repeated slashes are removed from the text.
     */
    private static function expand(string $path): string
    {
        if ($path[0] === '~') {
            $path = getenv('HOME', true) . substr($path, 1);
        }

        if (!str_starts_with($path, '/')) {
            $path = getcwd() . '/' . $path;
        }

        $names = [];
        foreach (explode('/', $path) as $name) {
            if ($name === '..') {
                array_pop($names);
            } elseif ($name !== '' && $name !== '.') {
                $names[] = $name;
            }
        }

        // A trailing slash stays: the last name is then empty and the one before is a directory.
        if (preg_match('#/(\.\.?)?$#D', $path) === 1) {
            $names[] = '';
        }

        return '/' . implode('/', $names);
    }

    /** One unit for each character, and two for a character of four bytes. */
    private static function utf16Length(string $name): int
    {
        return (int) preg_match_all('/[^\x80-\xBF]/', $name) + (int) preg_match_all('/[\xF0-\xF7]/', $name);
    }
}
