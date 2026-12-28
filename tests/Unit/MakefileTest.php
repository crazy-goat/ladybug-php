<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Runs targets of the real Makefile in a scratch directory, with phpize, configure and docker
 * replaced by stubs.
 */
#[CoversNothing]
final class MakefileTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ladybug-make-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/bin', 0o777, true);
        mkdir($this->root . '/ext');
        copy(__DIR__ . '/../../Makefile', $this->root . '/Makefile');

        $this->stub('bin/phpize', '');
        $this->stub('bin/docker', '');
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->root);
    }

    public function testAModeSwitchRemovesTheObjectsWhenMakeCleanFails(): void
    {
        $this->configureWrites('all:\n\t@true\nclean:\n\t@false\n');
        file_put_contents($this->root . '/ext/Makefile', "clean:\n\t@false\n");
        file_put_contents($this->root . '/ext/.build-mode', "asan\n");
        mkdir($this->root . '/ext/.libs');
        mkdir($this->root . '/ext/modules');
        $stale = ['ext/ladybug.lo', 'ext/ladybug.o', 'ext/.libs/ladybug.o', 'ext/modules/ladybug.so'];
        foreach ($stale as $file) {
            file_put_contents($this->root . '/' . $file, 'asan');
        }

        [$status, $output] = $this->make('ext');

        self::assertSame(0, $status, $output);
        foreach ($stale as $file) {
            self::assertFileDoesNotExist($this->root . '/' . $file);
        }

        self::assertStringEqualsFile($this->root . '/ext/.build-mode', "shared\n");
    }

    public function testAFailedBuildLeavesNoModeMarker(): void
    {
        $this->configureWrites('all:\n\t@false\n');
        file_put_contents($this->root . '/ext/.build-mode', "asan\n");

        [$status, $output] = $this->make('ext');

        self::assertNotSame(0, $status, $output);
        self::assertFileDoesNotExist($this->root . '/ext/.build-mode');
    }

    public function testExtCleanRemovesEveryGeneratedFileWhenDistcleanFails(): void
    {
        mkdir($this->root . '/ext/tests');
        $generated = [];
        foreach (file(__DIR__ . '/../../ext/.gitignore', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $pattern) {
            if (str_starts_with($pattern, '#')) {
                continue;
            }

            $path = 'ext/' . str_replace('*', 'x', rtrim($pattern, '/'));
            if (str_ends_with($pattern, '/')) {
                mkdir($this->root . '/' . $path);
                $path .= '/x';
            }

            file_put_contents($this->root . '/' . $path, 'generated');
            $generated[] = $path;
        }

        file_put_contents($this->root . '/ext/Makefile', "distclean:\n\t@false\n");
        $sources = ['ext/config.m4', 'ext/ladybug.c', 'ext/tests/001-load.phpt'];
        foreach ($sources as $file) {
            file_put_contents($this->root . '/' . $file, 'source');
        }

        [$status, $output] = $this->make('ext-clean');

        self::assertSame(0, $status, $output);
        foreach ($generated as $file) {
            self::assertFileDoesNotExist($this->root . '/' . $file);
        }

        foreach ($sources as $file) {
            self::assertFileExists($this->root . '/' . $file);
        }
    }

    public function testTheSanitizerRunSaysThatTheExtensionIsNotBuilt(): void
    {
        [$status, $output] = $this->make('test-asan');

        self::assertNotSame(0, $status, $output);
        self::assertStringContainsString("ladybug.so is not built. Run 'make ext-asan' first.", $output);
    }

    public function testTheSanitizerRunSaysThatTheExtensionIsNotInstrumented(): void
    {
        mkdir($this->root . '/ext/modules');
        file_put_contents($this->root . '/ext/modules/ladybug.so', 'plain');

        [$status, $output] = $this->make('test-asan');

        self::assertNotSame(0, $status, $output);
        self::assertStringContainsString('ladybug.so is not instrumented', $output);
    }

    public function testTheInstallReproRunsWithoutABuildDirectory(): void
    {
        [$status, $output] = $this->make('docker-repro-install');

        self::assertSame(0, $status, $output);
        self::assertFileExists($this->root . '/build/repro-install.php');
    }

    /**
     * @param string $makefile in printf '%b' notation
     */
    private function configureWrites(string $makefile): void
    {
        $this->stub('ext/configure', "printf '%b' " . escapeshellarg($makefile) . ' > Makefile');
    }

    private function stub(string $path, string $body): void
    {
        file_put_contents($this->root . '/' . $path, "#!/bin/sh\n" . $body . "\n");
        chmod($this->root . '/' . $path, 0o755);
    }

    /**
     * @return array{int, string}
     */
    private function make(string $target): array
    {
        $command = 'PATH=' . escapeshellarg($this->root . '/bin') . ':"$PATH" make -C '
            . escapeshellarg($this->root) . ' ' . escapeshellarg($target) . ' 2>&1';
        exec($command, $output, $status);

        return [$status, implode("\n", $output)];
    }
}
