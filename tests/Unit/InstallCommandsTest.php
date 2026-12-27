<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The install commands that users copy: they must name a release, not a branch, and must not
 * run a download before anyone could read it.
 */
#[CoversNothing]
final class InstallCommandsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    #[TestWith(['README.md'])]
    #[TestWith(['tools/build-ext-mirror.sh'])]
    #[TestWith(['tools/prebuilt-README.txt'])]
    public function testNoDownloadIsPipedIntoAShell(string $path): void
    {
        // Backslash-newlines are joined, so that a pipe on the next line is seen too.
        $text = (string) preg_replace('/\\\\+\n/', ' ', $this->read($path));

        self::assertDoesNotMatchRegularExpression('/\b(curl|wget)\b[^\n]*\|\s*(sudo\s+)?(ba|z)?sh\b/', $text);
    }

    public function testTheMirrorReadmeDownloadsTheScriptOfItsOwnRelease(): void
    {
        preg_match_all(
            '~raw\.githubusercontent\.com/crazy-goat/ladybug-php/([^/]+)/~',
            $this->read('tools/build-ext-mirror.sh'),
            $m,
        );

        // `$version` is PHP_LADYBUG_VERSION, which `--push` checks against the tag.
        self::assertSame(['v${version}'], $m[1]);
    }

    public function testThePrebuiltExampleInstallsTheNewestRelease(): void
    {
        if (preg_match('/^## \[(\d+\.\d+\.\d+)] - /m', $this->read('CHANGELOG.md'), $released) !== 1) {
            self::fail('no released version heading found in CHANGELOG.md');
        }

        preg_match_all('/^V=([^;\s]+)/m', $this->read('README.md'), $m);

        self::assertSame(
            [$released[1]],
            $m[1],
            "README.md, \"Prebuilt extension binary\": set V={$released[1]}, the newest release in CHANGELOG.md.",
        );
    }

    public function testThePieExampleDownloadsTheScriptOfTheNewestRelease(): void
    {
        if (preg_match('/^## \[(\d+\.\d+\.\d+)] - /m', $this->read('CHANGELOG.md'), $released) !== 1) {
            self::fail('no released version heading found in CHANGELOG.md');
        }

        preg_match_all(
            '~raw\.githubusercontent\.com/crazy-goat/ladybug-php/([^/]+)/~',
            $this->read('README.md'),
            $m,
        );

        self::assertSame(['v' . $released[1]], $m[1]);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(self::ROOT . '/' . $path);

        self::assertIsString($contents, "Could not read {$path}.");

        return $contents;
    }
}
