<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs tools/verify-static-so.sh with a real PHP, a stand-in library behind vendor/autoload.php
 * and macOS mocked, so that only check 4 (INSTALL and LOAD) decides the outcome.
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
                public static function inMemory(Config $config): self { return new self(); }
                public function connect(): self { return $this; }
                public function run(string $query): void
                {
                    $failures = json_decode((string) getenv('FAKE_FAILURES'), true);
                    if (isset($failures[$query])) {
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
        $unreachable = '::warning::verify-static-so: NOT VERIFIED: INSTALL/LOAD (extension server unreachable)';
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
        yield 'server error' => [['INSTALL json' => $status(503, 'v0.24.0')], 1, [$failed]];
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

    /**
     * @param array<string, string> $failures
     * @param list<string> $lines
     */
    private function assertVerdict(array $failures, int $expected, array $lines, bool $checkout = true): void
    {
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

        try {
            self::assertTrue(mkdir($directory . '/bin', 0o777, true) && mkdir($directory . '/vendor'));
            foreach ($files as $name => $contents) {
                self::assertNotFalse(file_put_contents("{$directory}/{$name}", $contents));
            }
            self::assertTrue(chmod($directory . '/bin/uname', 0o755) && chmod($directory . '/bin/otool', 0o755));

            $environment = getenv();
            $environment['PATH'] = $directory . '/bin' . PATH_SEPARATOR . \dirname(PHP_BINARY)
                . PATH_SEPARATOR . ($environment['PATH'] ?? '');
            $environment['FAKE_FAILURES'] = json_encode($failures, JSON_THROW_ON_ERROR);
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
