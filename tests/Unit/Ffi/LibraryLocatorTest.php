<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit\Ffi;

use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\LibraryLocator;
use Ladybug\Exception\ConnectorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LibraryLocator::class)]
final class LibraryLocatorTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('LADYBUG_LIBRARY');
    }

    public function testAnExplicitPathIsTriedFirst(): void
    {
        $candidates = LibraryLocator::candidates('/custom/liblbug.so');

        self::assertSame('/custom/liblbug.so', $candidates[0]);
    }

    public function testTheEnvironmentVariableIsTriedBeforeSystemDirectories(): void
    {
        putenv('LADYBUG_LIBRARY=/from/env/liblbug.so');
        $candidates = LibraryLocator::candidates();

        self::assertSame('/from/env/liblbug.so', $candidates[0]);
    }

    public function testThePackageLibDirectoryIsSearched(): void
    {
        $candidates = LibraryLocator::candidates();
        $packageLib = \dirname(__DIR__, 3) . '/lib';

        self::assertNotEmpty(array_filter(
            $candidates,
            static fn(string $path): bool => str_starts_with($path, $packageLib),
        ), 'the release tarball unpacks into lib/, so it must be searched');
    }

    public function testTheLastCandidateIsABareSonameForTheDynamicLoader(): void
    {
        $candidates = LibraryLocator::candidates();
        self::assertNotEmpty($candidates);
        $last = $candidates[\count($candidates) - 1];

        self::assertStringNotContainsString('/', $last);
        self::assertStringStartsWith('liblbug', $last);
    }

    public function testCandidatesAreDeduplicated(): void
    {
        $candidates = LibraryLocator::candidates();

        self::assertSame(array_values(array_unique($candidates)), $candidates);
    }

    public function testAnExistingFileIsFound(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'liblbug');
        if ($file === false) {
            self::fail('could not create a temporary file');
        }

        try {
            self::assertSame($file, LibraryLocator::find($file));
        } finally {
            unlink($file);
        }
    }

    public function testAMissingExplicitPathIsNotReplacedByAnotherLibrary(): void
    {
        self::assertNull(LibraryLocator::find('/definitely/not/here/liblbug.so'));
    }

    public function testAMissingEnvironmentPathIsNotReplacedByAnotherLibrary(): void
    {
        putenv('LADYBUG_LIBRARY=/definitely/not/here/liblbug.so');

        self::assertNull(LibraryLocator::find());
        self::assertFalse(FfiConnector::isAvailable());
    }

    public function testABareNameTheLoaderCannotOpenIsNotFound(): void
    {
        self::assertNull(LibraryLocator::find('liblbug-definitely-not-here.so'));
    }

    public function testDisabledFfiIsNotReportedAsAMissingLibrary(): void
    {
        if (!\extension_loaded('FFI')) {
            self::markTestSkipped('needs ext-ffi');
        }

        // ffi.enable cannot be changed at runtime, hence the second process.
        $code = 'require ' . var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . 'try { new ' . FfiConnector::class . '("liblbug-definitely-not-here.so"); }'
            . 'catch (\Throwable $e) { echo $e->getMessage(); }';
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -d ffi.enable=0 -r ' . escapeshellarg($code));

        self::assertStringContainsString('FFI API is restricted', (string) $output);
    }

    public function testAPreloadRestrictionInAWebSapiIsNotReportedAsAMissingLibrary(): void
    {
        $cgi = PHP_BINDIR . '/php-cgi';
        if (!\extension_loaded('FFI') || !is_executable($cgi)) {
            self::markTestSkipped('needs ext-ffi and php-cgi');
        }

        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';
        $code = '<?php require ' . var_export($autoload, true) . ';'
            . 'try { new ' . FfiConnector::class . '("liblbug-definitely-not-here.so"); }'
            . 'catch (\Throwable $e) { echo $e->getMessage(); }';
        $command = 'printf %s ' . escapeshellarg($code) . ' | ' . escapeshellarg($cgi)
            . ' -q -d ffi.enable=preload -d opcache.enable=1 -d ' . escapeshellarg('opcache.preload=' . $autoload);
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $command .= ' -d opcache.preload_user=root';
        }

        self::assertStringContainsString('FFI API is restricted', (string) shell_exec($command));
    }

    public function testFailureListsEveryPathTried(): void
    {
        // The message is the whole value of this failure mode: "not found" without the
        // search path is the single most common deployment complaint for FFI bindings.
        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessageMatches('~LADYBUG_LIBRARY.*/definitely/not/here/liblbug\.so~s');

        LibraryLocator::findOrFail('/definitely/not/here/liblbug.so');
    }
}
