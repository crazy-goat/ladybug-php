<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the two scripts release.yaml calls, with `gh` replaced by a stand-in that keeps the
 * release in a directory.
 */
#[CoversNothing]
final class ReleaseScriptsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private const FAKE_GH = <<<'BASH'
        #!/usr/bin/env bash
        set -eu
        echo "$*" >> "$FAKE/log"
        if [ "$1" = api ]; then
            jq -r "$4" "$FAKE/runs.json"
            exit
        fi
        command="$2"
        shift 3
        case "$command" in
            view)
                [ -z "${FAKE_VIEW_ERROR:-}" ] || { echo "$FAKE_VIEW_ERROR" >&2; exit 1; }
                [ -d "$FAKE/release" ] || { echo "release not found" >&2; exit 1; }
                if [ -f "$FAKE/draft" ]; then echo true; else echo false; fi
                ls "$FAKE/release"
                ;;
            create)
                mkdir "$FAKE/release"
                for argument in "$@"; do
                    case "$argument" in */*) cp "$argument" "$FAKE/release/" ;; esac
                done
                ;;
            upload)
                clobber=0
                case " $* " in *" --clobber "*) clobber=1 ;; esac
                for argument in "$@"; do
                    [ "$argument" != --clobber ] || continue
                    if [ "$clobber" = 0 ] && [ -e "$FAKE/release/${argument##*/}" ]; then
                        echo "asset already exists" >&2
                        exit 1
                    fi
                    cp "$argument" "$FAKE/release/"
                done
                ;;
            download) cp "$FAKE/release/$2" "$4/" ;;
            edit) rm "$FAKE/draft" ;;
        esac
        BASH;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ladybug-release-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory . '/bin', 0o777, true) && mkdir($this->directory . '/dist'));
        $this->write('bin/gh', self::FAKE_GH);
        self::assertTrue(chmod($this->directory . '/bin/gh', 0o755));
        $this->write('notes.md', "notes\n");
        $this->ciRuns([['main', 'success']]);
        foreach (self::archives() as $name) {
            $this->write("dist/{$name}", "built {$name}");
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    public function testExpectedArchivesAreTheBuildMatrix(): void
    {
        $workflow = (string) file_get_contents(self::ROOT . '/.github/workflows/release.yaml');
        $script = (string) file_get_contents(self::ROOT . '/tools/publish-release.sh');

        if (preg_match('/^ +php: \[(.+)\]$/m', $workflow, $php) !== 1) {
            self::fail('PHP matrix not found in release.yaml');
        }
        preg_match_all('/platform: ([\w-]+) \}/', $workflow, $platforms);

        self::assertStringContainsString('for php in ' . str_replace(["'", ','], '', $php[1]) . ';', $script);
        self::assertStringContainsString('for platform in ' . implode(' ', $platforms[1]) . ';', $script);
    }

    public function testCreatesTheReleaseWithMatchingChecksums(): void
    {
        $this->assertPublished($this->publish());
        self::assertStringContainsString('release create v1.2.3', $this->log());
        self::assertStringNotContainsString('--prerelease', $this->log());
    }

    public function testRefusesAnIncompleteSet(): void
    {
        unlink($this->directory . '/dist/' . self::archives()[14]);

        $this->assertRefused($this->publish(), 'missing ' . self::archives()[14]);
    }

    public function testRefusesAnUnexpectedArchive(): void
    {
        $this->write('dist/ladybug-1.2.2-php8.2-linux-x86_64.tar.gz', 'old');

        $this->assertRefused($this->publish(), 'expected 15 archives, got 16');
    }

    /**
     * @return iterable<string, array{list<array{string, ?string}>}>
     */
    public static function notGreen(): iterable
    {
        yield 'no run' => [[]];
        yield 'failed' => [[['main', 'failure']]];
        yield 'cancelled' => [[['main', 'cancelled']]];
        yield 'still running' => [[['main', null]]];
        yield 'green on another branch only' => [[['feature', 'success']]];
    }

    /**
     * @param list<array{string, ?string}> $runs
     */
    #[DataProvider('notGreen')]
    public function testRefusesWithoutAGreenCiRun(array $runs): void
    {
        $this->ciRuns($runs);

        $this->assertRefused($this->publish(), 'no successful CI run');
    }

    public function testACancelledDuplicateDoesNotHideAGreenRun(): void
    {
        $this->ciRuns([['main', 'cancelled'], ['main', 'success']]);

        $this->assertPublished($this->publish());
    }

    public function testDoesNotTreatALookupErrorAsAMissingRelease(): void
    {
        $this->assertRefused($this->publish(['FAKE_VIEW_ERROR' => 'HTTP 502']), 'HTTP 502');
    }

    public function testCompletesALeftoverDraft(): void
    {
        $this->release([self::archives()[0] => 'half an upload', 'SHA256SUMS' => 'stale']);
        $this->write('draft', '');

        $this->assertPublished($this->publish());
        self::assertFileDoesNotExist($this->directory . '/draft');
    }

    public function testAddsTheBinariesToAReleaseMadeByHand(): void
    {
        $this->release([]);

        $this->assertPublished($this->publish());
        self::assertStringNotContainsString('--clobber', $this->log());
    }

    public function testKeepsAttachedArchivesAndSumsWhatIsAttached(): void
    {
        $this->release([self::archives()[0] => 'published earlier']);

        $this->assertPublished($this->publish());
        self::assertStringEqualsFile($this->directory . '/release/' . self::archives()[0], 'published earlier');
    }

    public function testRerunOfACompleteReleaseUploadsNothing(): void
    {
        $this->assertPublished($this->publish());
        // A rebuild never gives the same bytes.
        foreach (self::archives() as $name) {
            $this->write("dist/{$name}", "rebuilt {$name}");
        }
        $this->write('log', '');

        $this->assertPublished($this->publish());
        self::assertStringNotContainsString('release upload', $this->log());
        self::assertStringEqualsFile($this->directory . '/release/' . self::archives()[0], 'built ' . self::archives()[0]);
    }

    public function testFailsRatherThanReplaceAPublishedChecksumFile(): void
    {
        $this->release([self::archives()[0] => 'published earlier', 'SHA256SUMS' => "0  other\n"]);

        $this->assertRefused($this->publish(), 'does not match the attached archives');
    }

    public function testFailsOnAForeignArchiveOnTheRelease(): void
    {
        $this->release(['other.tar.gz' => 'x']);

        $this->assertRefused($this->publish(), 'unexpected archive other.tar.gz');
    }

    public function testMarksAPreRelease(): void
    {
        $this->buildPreRelease();

        self::assertSame(0, $this->publish([], 'v1.2.3-rc.1')[0]);
        self::assertStringContainsString('--prerelease', $this->log());
    }

    public function testPublishesADraftOfAPreReleaseTagAsAPreRelease(): void
    {
        $this->buildPreRelease();
        $this->release([]);
        $this->write('draft', '');

        [$status, $output] = $this->publish([], 'v1.2.3-rc.1');

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('release edit v1.2.3-rc.1 --draft=false --verify-tag --prerelease', $this->log());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function tags(): iterable
    {
        yield 'matching' => ['v1.2.3', 0];
        yield 'header behind the tag' => ['v1.2.4', 1];
        yield 'pre-release of the header version' => ['v1.2.3-rc.1', 1];
    }

    #[DataProvider('tags')]
    public function testTagMustMatchTheExtensionVersion(string $tag, int $expected): void
    {
        self::assertTrue(mkdir($this->directory . '/tools') && mkdir($this->directory . '/ext'));
        self::assertTrue(copy(self::ROOT . '/tools/check-release-version.sh', $this->directory . '/tools/check.sh'));
        $this->write('ext/php_ladybug.h', "#define PHP_LADYBUG_VERSION \"1.2.3\"\n");

        [$status, $output] = $this->bash(['tools/check.sh', $tag]);

        self::assertSame($expected, $status, $output);
    }

    /**
     * @return list<string>
     */
    private static function archives(): array
    {
        $names = [];
        foreach (['8.2', '8.3', '8.4', '8.5', '8.6'] as $php) {
            foreach (['linux-x86_64', 'linux-aarch64', 'macos-arm64'] as $platform) {
                $names[] = "ladybug-1.2.3-php{$php}-{$platform}.tar.gz";
            }
        }

        return $names;
    }

    private function buildPreRelease(): void
    {
        foreach (self::archives() as $name) {
            rename("{$this->directory}/dist/{$name}", $this->directory . '/dist/' . str_replace('1.2.3', '1.2.3-rc.1', $name));
        }
    }

    private function write(string $path, string $contents): void
    {
        self::assertNotFalse(file_put_contents("{$this->directory}/{$path}", $contents));
    }

    /**
     * @param list<array{string, ?string}> $runs branch, conclusion
     */
    private function ciRuns(array $runs): void
    {
        $runs = array_map(static fn(array $run): array => ['head_branch' => $run[0], 'conclusion' => $run[1]], $runs);
        $this->write('runs.json', json_encode(['workflow_runs' => $runs], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, string> $assets
     */
    private function release(array $assets): void
    {
        self::assertTrue(mkdir($this->directory . '/release'));
        foreach ($assets as $name => $contents) {
            $this->write("release/{$name}", $contents);
        }
    }

    private function log(): string
    {
        return (string) file_get_contents($this->directory . '/log');
    }

    /**
     * @param array<string, string> $environment
     * @return array{int, string}
     */
    private function publish(array $environment = [], string $tag = 'v1.2.3'): array
    {
        return $this->bash(
            [(string) realpath(self::ROOT . '/tools/publish-release.sh'), $tag, 'abc123', 'dist', 'notes.md'],
            $environment,
        );
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $extra
     * @return array{int, string}
     */
    private function bash(array $arguments, array $extra = []): array
    {
        $environment = $extra + getenv();
        $environment['PATH'] = $this->directory . '/bin' . PATH_SEPARATOR . ($environment['PATH'] ?? '');
        $environment['FAKE'] = $this->directory;
        $environment['GITHUB_REPOSITORY'] = 'owner/repo';
        unset($environment['BASH_ENV']);

        $process = proc_open(
            ['bash', '-c', 'bash "$@" 2>&1', 'bash', ...$arguments],
            [1 => ['pipe', 'w']],
            $pipes,
            $this->directory,
            $environment,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    /**
     * The release holds all fifteen archives and a SHA256SUMS that describes exactly them.
     *
     * @param array{int, string} $result
     */
    private function assertPublished(array $result): void
    {
        self::assertSame(0, $result[0], $result[1]);

        $expected = self::archives();
        sort($expected);
        $sums = '';
        foreach ($expected as $name) {
            $sums .= hash_file('sha256', "{$this->directory}/release/{$name}") . "  {$name}\n";
        }
        self::assertStringEqualsFile($this->directory . '/release/SHA256SUMS', $sums);
    }

    /**
     * @param array{int, string} $result
     */
    private function assertRefused(array $result, string $message): void
    {
        self::assertSame(1, $result[0], $result[1]);
        self::assertStringContainsString($message, $result[1]);
        $log = is_file($this->directory . '/log') ? $this->log() : '';
        self::assertDoesNotMatchRegularExpression('/release (create|upload|edit)/', $log);
    }
}
