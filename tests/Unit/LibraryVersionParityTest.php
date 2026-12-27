<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\Connector\LibraryVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The supported liblbug version is stated in seven places that cannot share a constant: the
 * PHP class, the extension's C header, the download script, the CI and release workflows, the
 * Dockerfile and the README commands. If they drift apart, one connector rejects a library the other accepts — or
 * worse, CI or a release installs a version nothing was verified against and the whole check
 * becomes decorative.
 *
 * @see LibraryVersion
 */
#[CoversClass(LibraryVersion::class)]
final class LibraryVersionParityTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testTheExtensionHeaderAgreesOnTheVerifiedVersion(): void
    {
        self::assertSame(
            LibraryVersion::VERIFIED,
            $this->define('LADYBUG_LIBLBUG_VERIFIED'),
            'ext/php_ladybug.h was built against a different liblbug than LibraryVersion::VERIFIED names.',
        );
    }

    public function testTheExtensionHeaderAgreesOnTheSupportedSeries(): void
    {
        self::assertSame(
            implode(',', LibraryVersion::SUPPORTED_SERIES),
            $this->define('LADYBUG_LIBLBUG_SERIES'),
            'The extension and the FFI connector would accept different liblbug releases.',
        );
    }

    public function testTheExtensionHeaderAgreesOnTheOverrideVariable(): void
    {
        // One escape hatch for both connectors, or the documented one only works for one.
        self::assertSame(LibraryVersion::OVERRIDE_ENV, $this->define('LADYBUG_ALLOW_ANY_LIBRARY_ENV'));
    }

    public function testTheDownloadScriptDefaultsToTheVerifiedVersion(): void
    {
        $script = $this->read('tools/fetch-liblbug.sh');

        if (preg_match('/^VERSION="\$\{VERSION:-([^}"]+)\}"/m', $script, $m) !== 1) {
            self::fail('Could not find the default version in tools/fetch-liblbug.sh.');
        }

        self::assertSame(LibraryVersion::VERIFIED, $m[1]);
    }

    public function testTheDownloadScriptPinsAChecksumForEveryArchiveOfTheVerifiedVersion(): void
    {
        $script = $this->read('tools/fetch-liblbug.sh');
        $version = LibraryVersion::VERIFIED;
        $platforms = ['linux-aarch64', 'linux-x86_64', 'osx-arm64', 'osx-x86_64'];
        $archives = [];

        foreach ($platforms as $platform) {
            $archives[] = "liblbug-{$platform}";
            // The static Linux builds carry a -compat/-perf suffix, the macOS ones do not.
            $suffixes = str_starts_with($platform, 'linux-') ? ['-compat', '-perf'] : [''];

            foreach ($suffixes as $suffix) {
                $archives[] = "liblbug-static-{$platform}{$suffix}";
            }
        }

        foreach ($archives as $archive) {
            self::assertMatchesRegularExpression(
                '/"' . preg_quote("{$version}/{$archive}.tar.gz", '/') . '"\)\s+echo "[0-9a-f]{64}"/',
                $script,
                "tools/fetch-liblbug.sh pins no SHA-256 for {$archive} {$version}.",
            );
        }
    }

    #[TestWith(['.github/workflows/ci.yml'])]
    #[TestWith(['.github/workflows/release.yaml'])]
    public function testTheWorkflowInstallsTheVerifiedVersion(string $path): void
    {
        // Every definition, so that a job-level `env:` cannot override the checked one.
        preg_match_all('/^\s*LIBLBUG_VERSION:[ \t]*[\'"]?([^\'"\s#]+)/m', $this->read($path), $m);

        self::assertNotEmpty($m[1], "Could not find LIBLBUG_VERSION in {$path}.");
        self::assertSame([LibraryVersion::VERIFIED], array_values(array_unique($m[1])), $path);
    }

    public function testTheDockerfileFetchesTheVerifiedVersion(): void
    {
        preg_match_all('/fetch-liblbug\.sh[ \t]+(\S+)/', $this->read('Dockerfile'), $m);

        self::assertNotEmpty($m[1], 'Could not find a fetch-liblbug.sh call in the Dockerfile.');
        self::assertSame([LibraryVersion::VERIFIED], array_values(array_unique($m[1])), 'Dockerfile');
    }

    public function testTheReadmeCommandsFetchTheVerifiedVersion(): void
    {
        preg_match_all('/fetch-liblbug\.sh[ \t]+(\d[^\s`]*)/', $this->read('README.md'), $m);

        self::assertNotEmpty($m[1], 'Could not find a fetch-liblbug.sh command in README.md.');
        self::assertSame([LibraryVersion::VERIFIED], array_values(array_unique($m[1])), 'README.md');
    }

    public function testTheSupportedSeriesContainsTheVerifiedVersion(): void
    {
        self::assertContains(LibraryVersion::series(LibraryVersion::VERIFIED), LibraryVersion::SUPPORTED_SERIES);
    }

    private function define(string $name): string
    {
        $header = $this->read('ext/php_ladybug.h');

        if (preg_match('/^#define\s+' . preg_quote($name, '/') . '\s+"([^"]*)"/m', $header, $m) !== 1) {
            self::fail("ext/php_ladybug.h no longer defines {$name}.");
        }

        return $m[1];
    }

    private function read(string $path): string
    {
        $full = self::ROOT . '/' . $path;
        $contents = is_file($full) ? file_get_contents($full) : false;

        self::assertIsString($contents, "Could not read {$path}.");

        return $contents;
    }
}
