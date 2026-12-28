<?php

declare(strict_types=1);

namespace Ladybug\Connector;

use Ladybug\Config;
use Ladybug\Connector\Ext\ExtConnector;
use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\LibraryLoader;
use Ladybug\Connector\Ffi\LibraryLocator;
use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\IncompatibleLibraryException;
use Ladybug\Exception\InvalidArgumentException;

/**
 * Picks a connector. In order of precedence:
 *
 *   1. Config::$connector — an explicit choice, which fails loudly if unavailable
 *   2. LADYBUG_CONNECTOR — same, for deployment-time overrides without touching code
 *   3. highest priority available backend: native extension, then FFI
 *
 * A non-empty Config::$libraryPath replaces step 3 with FFI and no fallback, because no other
 * built-in backend can use it; asking for 'ext' together with it is an error.
 *
 * A registry rather than a hardcoded match, so an application can register its own
 * backend (an in-memory fake for tests, or a future remote/HTTP connector) and have the
 * same selection rules apply to it.
 */
final class ConnectorFactory
{
    /** @var array<string, class-string<Connector>> */
    private const BUILT_IN = [
        'ext' => ExtConnector::class,
        'ffi' => FfiConnector::class,
    ];

    /** @var array<string, class-string<Connector>> */
    private static array $registry = self::BUILT_IN;

    /** @var array<string, Connector> */
    private static array $instances = [];

    /**
     * @param class-string<Connector> $class
     *
     * @throws InvalidArgumentException if $class does not implement Connector
     */
    public static function register(string $id, string $class): void
    {
        if (!is_a($class, Connector::class, true)) {
            throw new InvalidArgumentException("{$class} does not implement " . Connector::class . '.');
        }

        self::$registry[$id] = $class;
        unset(self::$instances[$id]);
    }

    /**
     * Connectors are stateless with respect to databases, so one instance per backend is
     * reused for the lifetime of the process — this also means liblbug is dlopen'ed once.
     *
     * @throws IncompatibleLibraryException if no connector can be used and one of those tried refuses
     *                                      the version of liblbug
     * @throws ConnectorException           if the requested connector is unknown or unusable, or none
     *                                      is available
     */
    public static function create(?Config $config = null): Connector
    {
        $requested = self::requestedId($config);

        if ($requested !== null) {
            if ($requested === 'ext' && self::libraryPath($config) !== null) {
                throw new ConnectorException(
                    'Connector "ext" was requested, but Config::$libraryPath is set and only the FFI connector '
                    . 'can use it. Remove the path or the request for "ext".',
                );
            }

            return self::createSpecific($requested, $config);
        }

        if (self::libraryPath($config) !== null) {
            return self::createSpecific('ffi', $config, 'Config::$libraryPath selects connector "ffi", which is not usable');
        }

        $errors = [];
        $incompatible = null;
        foreach (self::candidateIds() as $id) {
            try {
                return self::instantiate($id, $config);
            } catch (ConnectorException $e) {
                // A candidate can still fail to construct (e.g. a library that is present
                // but unloadable). Fall through to the next one.
                $errors[$id] = $e->getMessage();
                if ($e instanceof IncompatibleLibraryException) {
                    $incompatible ??= $e;
                }
            }
        }

        $message = "No LadybugDB connector is available.\n" . self::diagnosticsText($config, $errors);

        throw $incompatible instanceof IncompatibleLibraryException
            ? new IncompatibleLibraryException($message, previous: $incompatible)
            : new ConnectorException($message);
    }

    private static function requestedId(?Config $config): ?string
    {
        if ($config instanceof Config && $config->connector !== null) {
            return $config->connector;
        }

        $fromEnvironment = getenv('LADYBUG_CONNECTOR');

        return \is_string($fromEnvironment) && $fromEnvironment !== '' ? $fromEnvironment : null;
    }

    /** Config::$libraryPath, with '' meaning unset, as in LibraryLocator. */
    private static function libraryPath(?Config $config): ?string
    {
        $path = $config?->libraryPath;

        return $path === '' ? null : $path;
    }

    private static function createSpecific(string $id, ?Config $config, ?string $failure = null): Connector
    {
        if (!isset(self::$registry[$id])) {
            throw new ConnectorException(\sprintf(
                'Unknown connector "%s". Registered: %s.',
                $id,
                implode(', ', array_keys(self::$registry)),
            ));
        }

        try {
            $class = self::$registry[$id];
            if (!self::bringsOwnLibrary($id, $config) && !$class::isAvailable()) {
                throw new ConnectorException(self::diagnostics($config)[$id]['detail']);
            }

            return self::instantiate($id, $config);
        } catch (ConnectorException $e) {
            $failure ??= "Connector \"{$id}\" was requested explicitly but is not usable";

            // An application can catch the subclass, so the wrapper keeps it.
            $wrapper = $e instanceof IncompatibleLibraryException ? $e::class : ConnectorException::class;

            throw new $wrapper(
                // The reason is in the line of this backend, so it is not repeated here.
                "{$failure}:\n" . self::diagnosticsText($config, [$id => $e->getMessage()]),
                $e->getCode(),
                previous: $e,
            );
        }
    }

    private static function instantiate(string $id, ?Config $config): Connector
    {
        $libraryPath = self::libraryPath($config);

        // A caller-supplied library path is specific to one FFI binding, so such an
        // instance is not shared through the cache.
        if ($id === 'ffi' && $libraryPath !== null) {
            return new FfiConnector($libraryPath);
        }

        return self::$instances[$id] ??= new (self::$registry[$id])();
    }

    /**
     * isAvailable() only knows the default search, so a Config::$libraryPath makes FFI a
     * candidate on its own; the constructor then reports whether the path works.
     */
    private static function bringsOwnLibrary(string $id, ?Config $config): bool
    {
        return $id === 'ffi'
            && self::libraryPath($config) !== null
            && FfiConnector::ffiIsUsable();
    }

    /** @return list<string> available backends, best first */
    public static function availableIds(): array
    {
        return iterator_to_array(self::candidateIds(), false);
    }

    /**
     * Lazy, best first: the FFI availability check can load liblbug, which must not happen
     * in a process where a better backend (with its own copy of liblbug) wins.
     *
     * @return \Generator<int, string>
     */
    private static function candidateIds(): \Generator
    {
        $priorities = [];
        foreach (self::$registry as $id => $class) {
            $priorities[$id] = $class::priority();
        }

        arsort($priorities);

        foreach (array_keys($priorities) as $id) {
            if (self::$registry[$id]::isAvailable()) {
                yield $id;
            }
        }
    }

    /**
     * Why each backend is or is not usable. Worth surfacing in a health check — most
     * deployment problems here are "the .so is not where you think it is".
     *
     * Pass the Config that the application uses: a libraryPath changes the answer.
     *
     * @return array<string, array{available: bool, priority: int, detail: string}>
     */
    public static function diagnostics(?Config $config = null): array
    {
        $libraryPath = self::libraryPath($config);
        $requested = self::requestedId($config);

        $report = [];
        foreach (self::$registry as $id => $class) {
            // With a libraryPath, only FFI or another explicitly requested backend can be used.
            $unused = $libraryPath !== null && $id !== 'ffi' && ($id === 'ext' || $id !== $requested);
            $ownPath = $libraryPath !== null && $id === 'ffi';
            // Ask about the file that an open would load, whatever named it.
            $refused = match (true) {
                $id !== 'ffi' => null,
                $ownPath && $requested === 'ext' => 'not used: connector "ext" is requested together with libraryPath, which is an error',
                $class === FfiConnector::class && FfiConnector::ffiIsUsable() => LibraryLoader::refusal(
                    LibraryLocator::find($libraryPath) ?? LibraryLocator::candidates($libraryPath)[0],
                ),
                default => null,
            };
            $available = match (true) {
                $unused, $refused !== null => false,
                $ownPath => FfiConnector::ffiIsUsable() && LibraryLocator::find($libraryPath) !== null,
                default => $class::isAvailable(),
            };
            $report[$id] = [
                'available' => $available,
                'priority' => $class::priority(),
                'detail' => match (true) {
                    $unused => 'not used: libraryPath is set',
                    $refused !== null => $refused,
                    $available => $ownPath ? "ready (libraryPath: {$libraryPath})" : 'ready',
                    $id === 'ext' => \extension_loaded(ExtConnector::EXTENSION)
                        ? 'ext-ladybug is loaded but reports a different ABI version than ' . ExtConnector::ABI_VERSION
                        : 'ext-ladybug is not loaded',
                    $id === 'ffi' => !FfiConnector::ffiIsUsable()
                        ? \sprintf('ext-ffi is unusable here (loaded=%s, ffi.enable=%s)', var_export(\extension_loaded('FFI'), true), var_export(\ini_get('ffi.enable'), true))
                            . ($ownPath ? "; libraryPath: {$libraryPath}" : '')
                        : ($ownPath
                            ? "liblbug not found at libraryPath {$libraryPath}"
                            : 'liblbug not found; tried: ' . implode(', ', LibraryLocator::candidates())),
                    default => 'unavailable',
                },
            ];
        }

        return $report;
    }

    /** @param array<string, string> $errors why a backend that was tried failed, by id */
    private static function diagnosticsText(?Config $config, array $errors): string
    {
        $lines = [];
        foreach (self::diagnostics($config) as $id => $info) {
            $lines[] = \sprintf(
                '  %-4s %s — %s',
                $id,
                $info['available'] && !isset($errors[$id]) ? '[ok]  ' : '[skip]',
                $errors[$id] ?? $info['detail'],
            );
        }

        return implode("\n", $lines);
    }

    /** Drops cached instances and any custom registration, leaving only the built-ins. */
    public static function reset(): void
    {
        self::$instances = [];
        self::$registry = self::BUILT_IN;
    }
}
