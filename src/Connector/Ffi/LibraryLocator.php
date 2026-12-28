<?php

declare(strict_types=1);

namespace Ladybug\Connector\Ffi;

use Ladybug\Exception\ConnectorException;
use Ladybug\Silence;

/**
 * Finds liblbug on disk.
 *
 * A path passed in Config, or else the LADYBUG_LIBRARY environment variable, is the only
 * candidate: if it does not work, nothing else is tried. Without either, first hit wins:
 *
 *   1. lib/ next to this package (where the release tarball unpacks)
 *   2. platform library directories
 *   3. the bare soname, if the dynamic loader can open it (on macOS only when the
 *      current directory is visible to PHP and has no file of that name)
 */
final class LibraryLocator
{
    private const FILENAMES = [
        'Darwin' => ['liblbug.dylib', 'liblbug.0.dylib'],
        'Windows' => ['lbug_shared.dll', 'lbug.dll'],
        'Linux' => ['liblbug.so', 'liblbug.so.0'],
        'BSD' => ['liblbug.so'],
        'Solaris' => ['liblbug.so'],
        'Unknown' => ['liblbug.so'],
    ];

    private const DIRECTORIES = [
        'Darwin' => ['/opt/homebrew/lib', '/usr/local/lib', '/usr/lib'],
        'Windows' => [],
        'Linux' => ['/usr/local/lib', '/usr/lib', '/usr/lib/x86_64-linux-gnu', '/usr/lib/aarch64-linux-gnu', '/lib'],
        'BSD' => ['/usr/local/lib', '/usr/lib'],
        'Solaris' => ['/usr/local/lib', '/usr/lib'],
        'Unknown' => ['/usr/local/lib', '/usr/lib'],
    ];

    /** @return list<string> every path that will be tried, in order */
    public static function candidates(?string $explicit = null): array
    {
        if ($explicit !== null && $explicit !== '') {
            return [$explicit];
        }

        $fromEnv = getenv('LADYBUG_LIBRARY');
        if (\is_string($fromEnv) && $fromEnv !== '') {
            return [$fromEnv];
        }

        $family = PHP_OS_FAMILY;
        $filenames = self::FILENAMES[$family];
        $packageLib = \dirname(__DIR__, 3) . '/lib';

        $paths = [];
        foreach ([$packageLib, ...self::DIRECTORIES[$family]] as $dir) {
            foreach ($filenames as $filename) {
                $paths[] = $dir . '/' . $filename;
            }
        }

        // Last resort: no directory, so the platform loader applies its own search path.
        $paths[] = $filenames[0];

        return array_values(array_unique($paths));
    }

    public static function find(?string $explicit = null): ?string
    {
        foreach (self::candidates($explicit) as $path) {
            if (!str_contains($path, '/') && !str_contains($path, '\\')) {
                // A bare soname cannot be stat'ed, so ask the loader. If FFI itself is
                // unusable we cannot ask: hand the name on, so that loading it reports why.
                // The macOS loader also looks in the current directory, so a name
                // we chose ourselves must not pick up a file that happens to lie there (#43).
                // List the directory instead of asking about the file: under open_basedir
                // is_file() is false for a symlink that points outside it. Without case,
                // as on APFS. Skip the name whenever we cannot look.
                $plantable = PHP_OS_FAMILY === 'Darwin' && ($explicit ?? '') === '' && (string) getenv('LADYBUG_LIBRARY') === ''
                    && (($cwd = getcwd()) === false || ($names = Silence::call(static fn(): array|false => scandir($cwd))) === false
                        || preg_grep('/^' . preg_quote($path, '/') . '$/i', $names) !== []);
                if (!$plantable && (!FfiConnector::ffiIsUsable() || LibraryLoader::canLoad($path))) {
                    return $path;
                }

                continue;
            }

            // Quietly: open_basedir makes is_file() warn.
            if (Silence::call(static fn(): bool => is_file($path))) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @throws ConnectorException if liblbug is not found or must not be loaded
     */
    public static function findOrFail(?string $explicit = null): string
    {
        $path = self::find($explicit);
        if ($path === null) {
            // A bare name that find() could not probe: say that, not "not found".
            $name = self::candidates($explicit)[0];
            $refusal = str_contains($name, '/') || !FfiConnector::ffiIsUsable() ? null : LibraryLoader::refusal($name);
            if ($refusal !== null) {
                throw new ConnectorException($refusal);
            }

            throw new ConnectorException(
                "Could not locate liblbug. Set LADYBUG_LIBRARY, or pass libraryPath in Config. Tried:\n  "
                . implode("\n  ", self::candidates($explicit)),
            );
        }

        return $path;
    }
}
