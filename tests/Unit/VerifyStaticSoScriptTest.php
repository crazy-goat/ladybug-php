<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs tools/verify-static-so.sh with a real PHP, a stand-in library behind vendor/autoload.php
 * and the platform mocked, so that only check 4 (INSTALL and LOAD) and its preconditions decide
 * the outcome.
 */
#[CoversNothing]
final class VerifyStaticSoScriptTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../tools/verify-static-so.sh';

    private const FAKE_AUTOLOAD = <<<'PHP_WRAP'
        <?php

        namespace Ladybug\Exception {
            class QueryException extends \RuntimeException {}
        }

        namespace Ladybug {
            class Config
            {
                public function __construct(string $connector) {}
            }

            class Database
            {
                /** @var array<string, int> */
                private array $runs = [];

                public static function inMemory(Config $config): self { return new self(); }
                public function connect(): self { return $this; }
                public function run(string $query): void
                {
                    $failures = json_decode((string) getenv('FAKE_FAILURES'), true);
                    $this->runs[$query] = ($this->runs[$query] ?? 0) + 1;
                    // FAKE_TIMES: how many runs of a query fail before it works; unset means all.
                    $times = getenv('FAKE_TIMES');
                    if (isset($failures[$query]) && ($times === false || $this->runs[$query] <= (int) $times)) {
                        throw new Exception\QueryException($failures[$query]);
                    }
                }
                public function query(string $query): self { return $this; }
                public function fetchOne(): string { return '{"a":1}'; }
            }
        }
        PHP_WRAP;

    /**
     * @return iterable<string, array{array<string, string>, int, list<string>}>
     */
    public static function outcomes(): iterable
    {
        $download = 'IO exception: Failed to download extension: json at URL https://example.test/json';
        $status = static fn(int $code, string $version): string => "IO exception: HTTP Returns: {$code}, "
            . 'Failed to download extension: "json" from '
            . "https://extension.ladybugdb.com/{$version}/osx_arm64/json/libjson.lbug_extension.";
        $passed = 'verify-static-so: all checks passed';
        $unreachable = '::warning::verify-static-so: NOT VERIFIED: INSTALL/LOAD (extension server unavailable)';
        $failed = 'FAIL  INSTALL, LOAD or the JSON round-trip failed (exit 255';

        yield 'everything works' => [[], 0, ['ok    INSTALL and LOAD run', $passed]];
        yield 'no connection' => [
            ['INSTALL json' => "{$download} (ERROR: Could not establish connection)"],
            0,
            [$unreachable],
        ];
        yield 'connection timeout' => [
            ['INSTALL fts' => "{$download} (ERROR: Connection timed out)"],
            0,
            [$unreachable],
        ];
        yield '404 from the extension server' => [['INSTALL json' => $status(404, 'v0.24.0')], 1, [$failed]];
        yield 'server error' => [['INSTALL json' => $status(503, 'v0.24.0')], 0, [$unreachable]];
        yield 'undefined symbol on LOAD' => [['LOAD json' => 'IO exception: undefined symbol: _ZN4lbug'], 1, [$failed]];
        yield 'a LOAD failure is never offline' => [
            ['LOAD vector' => "{$download} (ERROR: Could not establish connection)"],
            1,
            [$failed],
        ];
    }

    /**
     * @param array<string, string> $failures query => exception message
     * @param list<string> $lines
     */
    #[DataProvider('outcomes')]
    public function testInstallAndLoadVerdict(array $failures, int $expected, array $lines): void
    {
        $this->assertVerdict($failures, $expected, $lines);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transientFailures(): iterable
    {
        yield 'no connection' => ['Failed to download extension: json (ERROR: Could not establish connection)'];
        yield 'server error' => ['HTTP Returns: 503, Failed to download extension: "json"'];
    }

    #[DataProvider('transientFailures')]
    public function testARequiredVerdictFailsWhenTheServerStaysUnavailable(string $message): void
    {
        $output = $this->assertVerdict(
            ['INSTALL json' => $message],
            1,
            ['FAIL  NOT VERIFIED is fatal here (LADYBUG_REQUIRE_VERIFIED=1): INSTALL/LOAD (extension server unavailable)'],
            environment: ['LADYBUG_REQUIRE_VERIFIED' => '1'],
        );

        self::assertSame(3, substr_count($output, $message), $output);
    }

    #[DataProvider('transientFailures')]
    public function testATransientFailureIsRetried(string $message): void
    {
        $this->assertVerdict(
            ['INSTALL json' => $message],
            0,
            [$message, 'verify-static-so: all checks passed'],
            environment: ['LADYBUG_REQUIRE_VERIFIED' => '1', 'FAKE_TIMES' => '1'],
        );
    }

    public function testAClientErrorIsNotRetried(): void
    {
        $this->assertVerdict(
            ['INSTALL json' => 'HTTP Returns: 404, Failed to download extension: "json"'],
            1,
            ['FAIL  INSTALL, LOAD or the JSON round-trip failed'],
            environment: ['FAKE_TIMES' => '1'],
        );
    }

    public function testABareLibraryIsReportedAsNotVerified(): void
    {
        // Outside a checkout nothing runs INSTALL or LOAD; the empty stand-in does not load either.
        $this->assertVerdict(
            [],
            1,
            ['::warning::verify-static-so: NOT VERIFIED: INSTALL/LOAD (no vendor/autoload.php, not run)'],
            checkout: false,
        );
    }

    public function testARequiredVerdictFailsForABareLibrary(): void
    {
        $this->assertVerdict(
            [],
            1,
            ['FAIL  NOT VERIFIED is fatal here (LADYBUG_REQUIRE_VERIFIED=1): INSTALL/LOAD (no vendor/autoload.php'],
            checkout: false,
            environment: ['LADYBUG_REQUIRE_VERIFIED' => '1'],
        );
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function crashConditions(): iterable
    {
        yield 'libstdc++ in the process' => [
            '7f00 r-xp /usr/lib/x86_64-linux-gnu/libstdc++.so.6.0.33',
            0,
            'ok    libstdc++ is in the PHP process',
        ];
        yield 'no libstdc++ in the process' => [
            '7f00 r-xp /usr/lib/x86_64-linux-gnu/libc.so.6',
            1,
            'FAIL  no libstdc++ in the PHP process',
        ];
    }

    #[DataProvider('crashConditions')]
    public function testLinuxRequiresTheCrashConditions(string $maps, int $expected, string $line): void
    {
        $this->assertVerdict([], $expected, [$line], maps: $maps);
    }

    /**
     * @param array<string, string> $failures
     * @param list<string> $lines
     * @param string|null $maps the PHP process's /proc/self/maps on a mocked Linux; null mocks macOS
     * @param array<string, string> $environment
     */
    private function assertVerdict(
        array $failures,
        int $expected,
        array $lines,
        bool $checkout = true,
        ?string $maps = null,
        array $environment = [],
    ): string {
        $directory = sys_get_temp_dir() . '/ladybug-verify-' . bin2hex(random_bytes(6));
        $files = [
            'bin/uname' => "#!/bin/sh\necho Darwin\n",
            'bin/otool' => "#!/bin/sh\nexit 0\n",
            'vendor/autoload.php' => self::FAKE_AUTOLOAD,
            'ladybug.so' => '',
        ];
        if (!$checkout) {
            unset($files['vendor/autoload.php']);
        }
        if ($maps !== null) {
            $files['bin/uname'] = "#!/bin/sh\necho Linux\n";
            $files['bin/ldd'] = "#!/bin/sh\nexit 0\n";
            // Enough liblbug symbols and get_module to satisfy the export checks.
            $files['bin/nm'] = "#!/bin/sh\nawk 'BEGIN { for (i = 0; i < 501; i++) print \"0 T _ZN4lbug\" i;"
                . " print \"0 T get_module\" }'\n";
            // Answers the maps probe; everything else goes to the real PHP.
            $files['bin/php'] = "#!/bin/sh\ncase \"\$*\" in */proc/self/maps*) echo \"\$FAKE_MAPS\" ;;"
                . " *) exec '" . PHP_BINARY . "' \"\$@\" ;; esac\n";
        }

        try {
            self::assertTrue(mkdir($directory . '/bin', 0o777, true) && mkdir($directory . '/vendor'));
            foreach ($files as $name => $contents) {
                self::assertNotFalse(file_put_contents("{$directory}/{$name}", $contents));
            }
            foreach (glob($directory . '/bin/*') ?: [] as $tool) {
                self::assertTrue(chmod($tool, 0o755));
            }

            $overrides = $environment;
            $environment = getenv();
            unset($environment['LADYBUG_REQUIRE_VERIFIED'], $environment['FAKE_TIMES']);
            $environment['LADYBUG_VERIFY_RETRY_DELAY'] = '0';
            $environment = $overrides + $environment;
            $environment['PATH'] = $directory . '/bin' . PATH_SEPARATOR . \dirname(PHP_BINARY)
                . PATH_SEPARATOR . ($environment['PATH'] ?? '');
            $environment['FAKE_FAILURES'] = json_encode($failures, JSON_THROW_ON_ERROR);
            $environment['FAKE_MAPS'] = (string) $maps;
            unset($environment['BASH_ENV']);

            // The empty ladybug.so makes PHP warn at startup and carry on, which is all it has to do.
            $process = proc_open(
                ['bash', '-c', 'bash "$1" ladybug.so 2>&1', 'bash', self::SCRIPT],
                [1 => ['pipe', 'w']],
                $pipes,
                $directory,
                $environment,
            );
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);

            self::assertSame($expected, proc_close($process), $output);
            foreach ($lines as $line) {
                self::assertStringContainsString($line, $output);
            }

            return $output;
        } finally {
            foreach (array_keys($files) as $name) {
                @unlink("{$directory}/{$name}");
            }
            @rmdir($directory . '/bin');
            @rmdir($directory . '/vendor');
            @rmdir($directory);
        }
    }
}
