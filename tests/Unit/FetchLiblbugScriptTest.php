<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\Connector\LibraryVersion;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class FetchLiblbugScriptTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private const MOCK_COMMAND = <<<'SH_WRAP'
        #!/bin/sh
        case "${0##*/}" in
            uname)
                case "$1" in
                    -s) printf 'Linux\n' ;;
                    -m) printf 'x86_64\n' ;;
                    *) exit 2 ;;
                esac
                ;;
            curl)
                [ -z "${MOCK_CURL_FAIL:-}" ] || exit 22
                while [ "$#" -gt 0 ]; do
                    if [ "$1" = '-o' ]; then
                        : > "$2"
                        exit 0
                    fi
                    shift
                done
                exit 2
                ;;
            sha256sum)
                printf '%s  %s\n' "${MOCK_SHA256:-$LIBLBUG_SHA256}" "$1"
                ;;
            tar)
                case "$1" in
                    tzf) printf 'liblbug.so\n' ;;
                    xzf)
                        : > "$4/lbug.h"
                        case "$2" in
                            *liblbug-static-*) : > "$4/liblbug.a" ;;
                            *) : > "$4/liblbug.so" ;;
                        esac
                        ;;
                    *) exit 2 ;;
                esac
                ;;
            *) exit 2 ;;
        esac
        SH_WRAP;

    public function testReadingFromStdinUnpacksIntoTheCurrentDirectory(): void
    {
        $testDirectory = sys_get_temp_dir() . '/ladybug-fetch-' . bin2hex(random_bytes(6));
        $mockBin = $testDirectory . '/bin';
        $workingDirectory = $testDirectory . '/work';

        try {
            if (!mkdir($workingDirectory, 0o777, true)) {
                self::fail("Could not create temporary test directory {$testDirectory}.");
            }

            $environment = $this->mockEnvironment($mockBin);
            $environment['PWD'] = $workingDirectory;

            $script = file_get_contents(self::ROOT . '/tools/fetch-liblbug.sh');
            self::assertIsString($script);

            [$exitCode, $stdout, $stderr] = $this->runCommand(
                ['bash', '-s', '0.24.1', '--static'],
                $script,
                $workingDirectory,
                $environment,
            );

            self::assertSame(0, $exitCode, "stdout:\n{$stdout}\nstderr:\n{$stderr}");
            self::assertFileExists($workingDirectory . '/lib/liblbug.a');
            self::assertDirectoryDoesNotExist($testDirectory . '/lib');
            self::assertStringContainsString('Unpacked into ' . $workingDirectory . '/lib:', $stdout);
        } finally {
            $this->removeDirectory($testDirectory);
        }
    }

    public function testStaticAloneFetchesTheDefaultVersion(): void
    {
        $this->inSandbox(function (string $directory, array $environment): void {
            [$exitCode, $stdout, $stderr] = $this->fetch($directory, $environment, '--static');

            self::assertSame(0, $exitCode, $stderr);
            self::assertStringContainsString('/download/v' . LibraryVersion::VERIFIED . '/liblbug-static-', $stdout);
        });
    }

    public function testStaticMayComeBeforeTheVersion(): void
    {
        $this->inSandbox(function (string $directory, array $environment): void {
            [$exitCode, $stdout, $stderr] = $this->fetch($directory, $environment, '--static', '9.9.9');

            self::assertSame(0, $exitCode, $stderr);
            self::assertStringContainsString('/download/v9.9.9/liblbug-static-', $stdout);
        });
    }

    /**
     * @param list<string> $arguments
     */
    #[TestWith([['--shared']])]
    #[TestWith([['v0.24.1']])]
    #[TestWith([['0.24.1', '0.24.1']])]
    public function testABadArgumentPrintsTheUsage(array $arguments): void
    {
        $this->inSandbox(function (string $directory, array $environment) use ($arguments): void {
            [$exitCode, $stdout, $stderr] = $this->fetch($directory, $environment, ...$arguments);

            self::assertSame(2, $exitCode, $stdout);
            self::assertStringContainsString('Usage:', $stderr);
            self::assertStringNotContainsString('Fetching', $stdout);
            self::assertDirectoryDoesNotExist($directory . '/lib');
        });
    }

    public function testTheSameVersionKeepsBothVariants(): void
    {
        $this->inSandbox(function (string $directory, array $environment): void {
            $this->fetch($directory, $environment, '0.24.1', '--static');
            [$exitCode, , $stderr] = $this->fetch($directory, $environment, '0.24.1');

            self::assertSame(0, $exitCode, $stderr);
            self::assertFileExists($directory . '/lib/liblbug.a');
            self::assertFileExists($directory . '/lib/liblbug.so');
        });
    }

    public function testAnotherVersionRemovesTheOldLibraryFiles(): void
    {
        $this->inSandbox(function (string $directory, array $environment): void {
            $this->fetch($directory, $environment, '0.24.1', '--static');
            touch($directory . '/lib/lbug.hpp');
            touch($directory . '/lib/other.txt');
            [$exitCode, $stdout, $stderr] = $this->fetch($directory, $environment, '9.9.9');

            self::assertSame(0, $exitCode, $stderr);
            self::assertStringContainsString(
                "Removing from {$directory}/lib, because it holds version 0.24.1: lbug.h lbug.hpp liblbug.a\n",
                $stdout,
            );
            self::assertFileDoesNotExist($directory . '/lib/liblbug.a');
            self::assertFileDoesNotExist($directory . '/lib/lbug.hpp');
            self::assertFileExists($directory . '/lib/liblbug.so');
            self::assertFileExists($directory . '/lib/other.txt');
        });
    }

    public function testADirectoryWithoutAStampIsCleaned(): void
    {
        $this->inSandbox(function (string $directory, array $environment): void {
            mkdir($directory . '/lib');
            touch($directory . '/lib/liblbug.a');
            [$exitCode, $stdout, $stderr] = $this->fetch($directory, $environment, '0.24.1');

            self::assertSame(0, $exitCode, $stderr);
            self::assertStringContainsString('because it records no version: liblbug.a', $stdout);
            self::assertFileDoesNotExist($directory . '/lib/liblbug.a');
        });
    }

    #[TestWith(['.liblbug-version'])]
    #[TestWith(['liblbug-backup'])]
    public function testADirectoryInTheWayStopsBeforeAnyChange(string $name): void
    {
        $this->inSandbox(function (string $directory, array $environment) use ($name): void {
            mkdir($directory . '/lib/' . $name, 0o777, true);
            touch($directory . '/lib/lbug.h');
            touch($directory . '/lib/liblbug.a');
            [$exitCode, , $stderr] = $this->fetch($directory, $environment, '0.24.1');

            self::assertSame(1, $exitCode);
            self::assertStringContainsString("{$directory}/lib/{$name} is a directory", $stderr);
            self::assertFileExists($directory . '/lib/lbug.h');
            self::assertFileExists($directory . '/lib/liblbug.a');
            self::assertFileDoesNotExist($directory . '/lib/liblbug.so');
        });
    }

    public function testAFailedMoveLeavesNoStamp(): void
    {
        $this->inSandbox(function (string $directory, array $environment): void {
            $this->fetch($directory, $environment, '0.24.1');
            file_put_contents($directory . '/bin/mv', "#!/bin/sh\nexit 1\n");
            chmod($directory . '/bin/mv', 0o755);
            [$exitCode, $stdout] = $this->fetch($directory, $environment, '0.24.1', '--static');

            self::assertNotSame(0, $exitCode, $stdout);
            self::assertStringNotContainsString('Unpacked into', $stdout);
            self::assertFileDoesNotExist($directory . '/lib/.liblbug-version');
        });
    }

    #[TestWith(['MOCK_CURL_FAIL'])]
    #[TestWith(['MOCK_SHA256'])]
    public function testAFailedDownloadOrChecksumKeepsTheOldFiles(string $failure): void
    {
        $this->inSandbox(function (string $directory, array $environment) use ($failure): void {
            $this->fetch($directory, $environment, '0.24.1');
            [$exitCode] = $this->fetch($directory, [...$environment, $failure => 'wrong'], '9.9.9');

            self::assertNotSame(0, $exitCode);
            self::assertFileExists($directory . '/lib/lbug.h');
            self::assertFileExists($directory . '/lib/liblbug.so');
            self::assertSame("0.24.1\n", file_get_contents($directory . '/lib/.liblbug-version'));
        });
    }

    /**
     * Runs $test with a copy of the script in a scratch directory and the network commands mocked.
     *
     * @param \Closure(string, array<string, string>): void $test
     */
    private function inSandbox(\Closure $test): void
    {
        $directory = sys_get_temp_dir() . '/ladybug-fetch-' . bin2hex(random_bytes(6));

        try {
            if (!mkdir($directory . '/tools', 0o777, true)
                || !copy(self::ROOT . '/tools/fetch-liblbug.sh', $directory . '/tools/fetch-liblbug.sh')) {
                self::fail("Could not copy the script to {$directory}.");
            }

            $test($directory, $this->mockEnvironment($directory . '/bin'));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    /**
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private function fetch(string $directory, array $environment, string ...$arguments): array
    {
        return $this->runCommand(
            ['bash', $directory . '/tools/fetch-liblbug.sh', ...array_values($arguments)],
            '',
            $directory,
            $environment,
        );
    }

    /**
     * @return array<string, string>
     */
    private function mockEnvironment(string $mockBin): array
    {
        if (!mkdir($mockBin)) {
            self::fail("Could not create {$mockBin}.");
        }

        foreach (['curl', 'sha256sum', 'tar', 'uname'] as $command) {
            $path = $mockBin . '/' . $command;
            if (file_put_contents($path, self::MOCK_COMMAND) === false || !chmod($path, 0o755)) {
                self::fail("Could not create the mocked {$command} command.");
            }
        }

        $environment = getenv();
        $environment['PATH'] = $mockBin . PATH_SEPARATOR . ($environment['PATH'] ?? '');
        $environment['LIBLBUG_SHA256'] = 'mocked-sha256';
        unset($environment['BASH_ENV']);

        return $environment;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private function runCommand(array $command, string $input, string $workingDirectory, array $environment): array
    {
        $pipes = [];
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workingDirectory,
            $environment,
        );
        if (!\is_resource($process)) {
            self::fail('Could not start Bash.');
        }

        try {
            $bytesWritten = fwrite($pipes[0], $input);
            fclose($pipes[0]);
            unset($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            unset($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            unset($pipes[2]);
            $exitCode = proc_close($process);
            $process = false;

            self::assertSame(\strlen($input), $bytesWritten);
            self::assertIsString($stdout);
            self::assertIsString($stderr);

            return [$exitCode, $stdout, $stderr];
        } finally {
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            if (\is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($directory);
    }
}
