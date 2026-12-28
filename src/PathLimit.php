<?php

declare(strict_types=1);

namespace Ladybug;

use Ladybug\Exception\InvalidArgumentException;

/**
 * Refuses a database path that the file system cannot follow: a path that is too long, one with
 * too many symbolic links, such as a link loop, or one through a directory without search
 * permission. liblbug 0.24.1 does not return an error for it: a
 * C++ exception leaves its C API and the process stops.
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
     * The length of ".wal.checkpoint". A read-write open stops the process when this suffix makes
     * the name too long. liblbug also makes ".checkpoint.intent.lock", but a read-write open
     * returns an error for that one, so a name that leaves no room for it still opens and writes.
     */
    private const SUFFIX = 15;

    /** The length of ".checkpoint.intent.lock": a read-only open stops the process for it too. */
    private const READ_ONLY_SUFFIX = 23;

    /**
     * @throws InvalidArgumentException if a name in the path or in a link target, or the whole
     *                                  path, is too long, if the path has too many symbolic
     *                                  links, if a directory has no search permission, or if a
     *                                  relative path has no working directory
     */
    public static function check(string $path, bool $readOnly): void
    {
        if ($path === '' || $path === ':memory:') {
            return;
        }

        $suffix = $readOnly ? self::READ_ONLY_SUFFIX : self::SUFFIX;
        $full = self::expand($path);
        $names = explode('/', $full);
        $last = array_key_last($names);

        foreach ($names as $index => $name) {
            $limit = $index === $last ? self::NAME_MAX - $suffix : self::NAME_MAX;
            $length = self::nameLength($name);

            if ($length > $limit) {
                throw new InvalidArgumentException(\sprintf(
                    'Cannot open the database: %s in the path is %d %s long and the limit is %d.',
                    $index === $last ? 'the file name' : 'a directory name',
                    $length,
                    self::nameUnit(),
                    $limit,
                ));
            }
        }

        // PHP_MAXPATHLEN is PATH_MAX, which includes the terminating NUL.
        $limit = \PHP_MAXPATHLEN - 1 - $suffix;
        $length = \strlen($full);

        // macOS also counts the path with the symbolic links of its directory resolved. The kernel
        // counts less for a relative link, so this can refuse a path that opens: on purpose.
        if (\PHP_OS_FAMILY === 'Darwin') {
            // The nearest directory that resolves: a path below it can already be too long.
            $directory = $full;
            do {
                $directory = substr($directory, 0, (int) strrpos($directory, '/'));
                // Quietly: open_basedir makes realpath() warn, and the open then decides.
                $real = $directory === '' ? false : Silence::call(static fn(): string|false => realpath($directory));
            } while ($real === false && $directory !== '');

            if ($real !== false) {
                $length = max($length, \strlen($real) + \strlen($full) - \strlen($directory));
            }
        }

        if ($length > $limit) {
            throw new InvalidArgumentException(\sprintf(
                'Cannot open the database: the full path is %d bytes long and the limit is %d.',
                $length,
                $limit,
            ));
        }

        // One handler for the whole walk: readlink() warns for each name that is not a link.
        $warning = '';
        Silence::call(static function () use ($full, &$warning): void {
            self::checkLinks($full, $warning);
        }, $warning);
    }

    /**
     * The path to give to liblbug. A thread safe PHP keeps its own working directory for each
     * thread, so chdir() does not move the process, and liblbug starts a relative path at the
     * directory of the process.
     */
    public static function forConnector(string $path): string
    {
        if (!\PHP_ZTS || $path === '' || $path === ':memory:' || $path[0] === '~') {
            return $path;
        }

        return self::absolute($path);
    }

    /** A relative path starts at the working directory that PHP sees. */
    private static function absolute(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }

        $directory = getcwd();
        // A thread safe PHP still names a working directory that is gone. open_basedir would make
        // is_dir() warn, and the open then decides.
        if ($directory === false || (\PHP_ZTS && \ini_get('open_basedir') === '' && !is_dir($directory))) {
            throw new InvalidArgumentException(
                'Cannot open the database: the path is relative and the working directory cannot be read. '
                . 'Use an absolute path.',
            );
        }

        return $directory . '/' . $path;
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

        $path = self::absolute($path);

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

    /**
     * Follows the symbolic links of the path as the kernel does, and stops at the limit that the
     * kernel has for one path. A target that does not exist is not an error: liblbug creates it.
     *
     * readlink() also tells that the kernel cannot look up a name, with the effective user of the
     * process. is_executable() asks access(), which uses the real user and can refuse a path that
     * opens.
     *
     * @param string $warning the last warning, which the caller's handler writes here
     */
    private static function checkLinks(string $full, string &$warning): void
    {
        $limit = \PHP_OS_FAMILY === 'Darwin' ? 32 : 40;
        $links = 0;
        $done = '';
        // A stack: the next name is at the end.
        $names = array_reverse(explode('/', $full));

        while ($names !== []) {
            $name = array_pop($names);

            if ($name === '') {
                continue;
            }
            // Only a link target has these. The kernel looks them up in the directory, so it
            // needs search permission there, which a name inside tells.
            if ($name === '.' || $name === '..') {
                $inside = $done . '/x';
                if (readlink($inside) === false && self::isDenied($warning, $done, self::deniedText()) && linkinfo($inside) === -1) {
                    throw self::unsearchable();
                }
                if ($name === '..') {
                    $done = substr($done, 0, (int) strrpos($done, '/'));
                }
                continue;
            }

            // The names of the path are checked already, so only a link target can fail here.
            $length = self::nameLength($name);
            if ($length > self::NAME_MAX) {
                throw new InvalidArgumentException(\sprintf(
                    'Cannot open the database: a name in the target of a symbolic link is %d %s long and the limit is %d.',
                    $length,
                    self::nameUnit(),
                    self::NAME_MAX,
                ));
            }

            // Also false outside open_basedir: the open then decides.
            $path = $done . '/' . $name;
            $target = readlink($path);

            if ($target === false) {
                // macOS can also deny the read of a link that it still follows: then linkinfo()
                // works, and only a name behind the link tells whether the target can be reached.
                if (self::isDenied($warning, $done, self::deniedText())
                    && (linkinfo($path) === -1 || (readlink($path . '/x') === false && self::isDenied($warning, $path, self::deniedText())))
                ) {
                    throw self::unsearchable();
                }

                $done = $path;
                continue;
            }
            if (++$links > $limit) {
                throw new InvalidArgumentException(\sprintf(
                    'Cannot open the database: the path has a symbolic link loop or more than %d symbolic links.',
                    $limit,
                ));
            }
            if (str_starts_with($target, '/')) {
                $done = '';
            }
            array_push($names, ...array_reverse(explode('/', $target)));
        }
    }

    private static function unsearchable(): InvalidArgumentException
    {
        return new InvalidArgumentException(
            'Cannot open the database: a directory in the path has no search permission.',
        );
    }

    /** The text of EACCES in the locale of the process, or null without ext-posix. */
    private static function deniedText(): ?string
    {
        return \function_exists('posix_strerror') ? posix_strerror(13) : null;
    }

    /**
     * Whether the warning of a failed lookup in $directory says EACCES. setlocale() can translate
     * the text, and only ext-posix gives the translation. Without it, a text that is not one of the
     * usual English ones makes access() answer. access() uses the real user, so it comes last.
     *
     * @param ?string $translated the result of deniedText()
     *
     * @phpstan-impure the file system can change between two calls
     */
    private static function isDenied(string $warning, string $directory, ?string $translated): bool
    {
        if (str_ends_with($warning, 'Permission denied')) {
            return true;
        }

        if ($translated !== null) {
            return str_ends_with($warning, $translated);
        }

        return preg_match('/(Invalid argument|No such file or directory|Not a directory)$/D', $warning) !== 1
            && is_dir($directory) && !is_executable($directory);
    }

    private static function nameLength(string $name): int
    {
        return \PHP_OS_FAMILY === 'Darwin' ? self::utf16Length($name) : \strlen($name);
    }

    private static function nameUnit(): string
    {
        return \PHP_OS_FAMILY === 'Darwin' ? 'UTF-16 units' : 'bytes';
    }

    /** One unit for each character, and two for a character of four bytes. */
    private static function utf16Length(string $name): int
    {
        return (int) preg_match_all('/[^\x80-\xBF]/', $name) + (int) preg_match_all('/[\xF0-\xF7]/', $name);
    }
}
