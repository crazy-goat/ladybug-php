<?php

declare(strict_types=1);

namespace Ladybug\Connector\Ffi;

use FFI\Exception;
use Ladybug\Exception\ConnectorException;
use Ladybug\Silence;

/**
 * The one place that loads liblbug into the process, so that the availability probe and the
 * connector bind it the same way.
 *
 * @internal
 */
final class LibraryLoader
{
    /** The first liblbug that cdef() bound: the maps only show one that is named liblbug*.so*. */
    private static ?string $opened = null;

    /**
     * @throws Exception if FFI cannot load it
     * @throws ConnectorException if loading $path would crash the process, see refusal()
     */
    public static function cdef(string $code, string $path): \FFI
    {
        $refusal = self::refusal($path);
        if ($refusal !== null) {
            throw new ConnectorException($refusal);
        }

        self::loadAheadOfFfi($path);

        $ffi = \FFI::cdef($code, $path);
        // Not after the '' probe of canLoad(), which succeeds for any shared library. A bare name
        // stays as it is: the loader does not look for it where realpath() does.
        if ($code !== '') {
            self::$opened ??= str_contains($path, '/') ? (Silence::call(static fn(): string|false => realpath($path)) ?: $path) : $path;
        }

        return $ffi;
    }

    /**
     * Asks PHP instead of reading ffi.enable: with "preload", a web SAPI allows the call only
     * from a preloaded file (or while preloading). PHP checks the file that calls FFI::cdef(),
     * so this probe must stay in the class that makes the real calls.
     */
    public static function isCdefAllowed(): bool
    {
        try {
            \FFI::cdef();

            return true;
        } catch (Exception) {
            return false;
        }
    }

    /** Whether the dynamic loader can open $name. A success leaves the library loaded. */
    public static function canLoad(string $name): bool
    {
        if (!\extension_loaded('FFI')) {
            return false;
        }

        try {
            self::cdef('', $name);

            return true;
        } catch (Exception|ConnectorException) {
            return false;
        }
    }

    /**
     * Why $path must not be loaded into this process, or null. It loads nothing.
     *
     * On Linux, a second and different liblbug file next to the first one segfaults on `INSTALL`,
     * and with the system libstdc++ mapped and the preload of loadAheadOfFfi() already on the
     * first query. A dynamically linked extension brings such a first file; a static one does not.
     */
    public static function refusal(string $path): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return null;
        }

        $loaded = self::$opened;
        if ($loaded === null) {
            $maps = Silence::call(static fn(): string|false => file_get_contents('/proc/self/maps'));
            if (!\is_string($maps) || preg_match('~/.*/liblbug[^/\n]*\.so[^/\n]*$~m', $maps, $match) !== 1) {
                return null;
            }

            $loaded = $match[0];
        }

        // A path that is no ELF file cannot become a second copy: let FFI say what is wrong with it.
        if (str_contains($path, '/') && Silence::call(static fn(): string|false => file_get_contents($path, length: 4)) !== "\x7fELF") {
            return null;
        }

        // RTLD_LAZY | RTLD_NOLOAD: a handle only if this name is a file that is already loaded.
        foreach (['libdl.so.2', 'libc.so.6'] as $provider) {
            try {
                $dl = \FFI::cdef('void *dlopen(const char *filename, int flags);', $provider);
                if ($dl->dlopen($path, 1 | 4) !== null) {
                    return null;
                }

                // For a bare name, "not loaded" does not tell whether such a file exists.
                $reason = str_contains($path, '/')
                    ? "Refusing to load liblbug from {$path}: this process already has another liblbug "
                        . "({$loaded}), and two different copies would segfault."
                    : "Cannot load liblbug \"{$path}\": no loaded library answers to this name, and the loader "
                        . "is not asked to load it next to {$loaded}.";

                return $reason . ' ' . self::advice($path, $loaded);
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /** What to change, by where $path came from. */
    private static function advice(string $path, string $loaded): string
    {
        $advice = match (true) {
            getenv('LADYBUG_LIBRARY') === $path => "Point LADYBUG_LIBRARY (or Config::\$libraryPath, which wins over it) at {$loaded}",
            \in_array($path, LibraryLocator::candidates(), true) => "Set LADYBUG_LIBRARY or Config::\$libraryPath to {$loaded}",
            default => "Set Config::\$libraryPath to {$loaded}, or remove it",
        };

        return $advice . (\extension_loaded('ladybug') ? ', or link the extension statically.' : '.');
    }

    /**
     * Loads liblbug ourselves, before FFI does, so that it is not bound with RTLD_DEEPBIND.
     *
     * liblbug's Linux build exports its statically linked libstdc++, including symbols with
     * STB_GNU_UNIQUE binding — locale facet ids; 132 on aarch64, 131 on x86_64 (liblbug 0.24.1),
     * counted with `nm -D --defined-only lib/liblbug.so | grep -c '^[0-9a-f]* u '`.
     * glibc binds those process-wide and ignores
     * RTLD_DEEPBIND for them, while ordinary globals honour it. ext/ffi dlopens with
     * RTLD_LAZY|RTLD_GLOBAL|RTLD_DEEPBIND, so if a system libstdc++ is already loaded (`intl`
     * links it) liblbug's locale registry ends up split across two runtimes, and the first
     * statement that compiles a std::regex — `INSTALL` does — segfaults inside std::codecvt.
     *
     * dlopen returns the existing handle for an already-loaded object without re-applying
     * flags, so getting there first with plain RTLD_LAZY is enough: FFI then inherits our
     * binding. Verified in a container with `intl`: 139 without this, 0 with it.
     *
     * Only when the hazard is actually present, which is also when it is safe to assume /proc
     * is readable. Best effort throughout: on any failure the caller is no worse off than
     * before, and LADYBUG_NO_PRELOAD=1 opts out.
     *
     * @see tools/repro-install-crash-dlopen.c for the same crash in C, without PHP
     */
    private static function loadAheadOfFfi(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || getenv('LADYBUG_NO_PRELOAD') !== false) {
            return;
        }

        // A libstdc++ arriving after liblbug is harmless; only one already mapped splits the
        // registry. Skipping the work in the common case keeps this out of everyone's way.
        $maps = Silence::call(static fn(): string|false => file_get_contents('/proc/self/maps'));
        if (!\is_string($maps) || !str_contains($maps, 'libstdc++')) {
            return;
        }

        // glibc 2.34 folded libdl into libc; try both rather than guess the platform's vintage.
        foreach (['libdl.so.2', 'libc.so.6'] as $provider) {
            try {
                $dl = \FFI::cdef('void *dlopen(const char *filename, int flags);', $provider);
                $dl->dlopen($path, 1); // RTLD_LAZY, deliberately not RTLD_GLOBAL

                return;
            } catch (\Throwable) {
                continue;
            }
        }
    }
}
