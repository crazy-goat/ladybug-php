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
                    if ($query === getenv('FAKE_FAILING_QUERY')) {
                        throw new Exception\QueryException((string) getenv('FAKE_MESSAGE'));
                    }
                }
                public function query(string $query): self { return $this; }
                public function fetchOne(): string { return '{"a":1}'; }
            }
        }
        PHP_WRAP;

    /**
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function outcomes(): iterable
    {
        $download = 'IO exception: Failed to download extension: json at URL https://example.test/json';
        $passed = 'ok    INSTALL and LOAD run';
        $noVerdict = 'note  could not reach the extension server';
        $failed = 'FAIL  INSTALL, LOAD or the JSON round-trip failed (exit 255';

        yield 'everything works' => ['', '', 0, $passed];
        yield 'no connection' => ['INSTALL json', "{$download} (ERROR: Could not establish connection)", 0, $noVerdict];
        yield 'connection timeout' => ['INSTALL fts', "{$download} (ERROR: Connection timed out)", 0, $noVerdict];
        yield 'server answers 404' => [
            'INSTALL json',
            'IO exception: HTTP Returns: 404, Failed to download extension: "json" from https://example.test/json.',
            1,
            $failed,
        ];
        yield 'undefined symbol on LOAD' => ['LOAD json', 'IO exception: undefined symbol: _ZN4lbug', 1, $failed];
        yield 'a LOAD failure is never offline' => [
            'LOAD vector',
            "{$download} (ERROR: Could not establish connection)",
            1,
            $failed,
        ];
    }

    #[DataProvider('outcomes')]
    public function testInstallAndLoadVerdict(string $failingQuery, string $message, int $expected, string $line): void
    {
        $directory = sys_get_temp_dir() . '/ladybug-verify-' . bin2hex(random_bytes(6));
        $files = [
            'bin/uname' => "#!/bin/sh\necho Darwin\n",
            'bin/otool' => "#!/bin/sh\nexit 0\n",
            'vendor/autoload.php' => self::FAKE_AUTOLOAD,
            'ladybug.so' => '',
        ];

        try {
            self::assertTrue(mkdir($directory . '/bin', 0o777, true) && mkdir($directory . '/vendor'));
            foreach ($files as $name => $contents) {
                self::assertNotFalse(file_put_contents("{$directory}/{$name}", $contents));
            }
            self::assertTrue(chmod($directory . '/bin/uname', 0o755) && chmod($directory . '/bin/otool', 0o755));

            $environment = getenv();
            $environment['PATH'] = $directory . '/bin' . PATH_SEPARATOR . \dirname(PHP_BINARY)
                . PATH_SEPARATOR . ($environment['PATH'] ?? '');
            $environment['FAKE_FAILING_QUERY'] = $failingQuery;
            $environment['FAKE_MESSAGE'] = $message;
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
            self::assertStringContainsString($line, $output);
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
