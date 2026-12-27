<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit\Ffi;

use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\LibraryLocator;
use Ladybug\Exception\ConnectorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return iterable<string, array{string, bool}> */
    public static function plantedLibraryCases(): iterable
    {
        yield 'a file, no open_basedir' => ['file', false];
        yield 'open_basedir hides the current directory' => ['file', true];
        yield 'a symlink that points outside open_basedir' => ['symlink', true];
        yield 'another letter case' => ['uppercase', false];
    }

    #[DataProvider('plantedLibraryCases')]
    public function testABareNameInTheCurrentDirectoryIsSkippedOnlyOnMacOs(string $kind, bool $openBasedir): void
    {
        putenv('LADYBUG_LIBRARY');
        $candidates = LibraryLocator::candidates();
        $name = $candidates[\count($candidates) - 1];
        self::assertSame(basename($name), $name);

        // A copy of the class in an empty package: no lib/, so the search reaches the bare name.
        // Every path written or removed here is inside this directory, which the test creates.
        $root = sys_get_temp_dir() . '/ladybug-locator-' . bin2hex(random_bytes(8));
        $copy = $root . '/src/Connector/Ffi/LibraryLocator.php';
        mkdir(\dirname($copy), 0o700, true);
        copy(\dirname(__DIR__, 3) . '/src/Connector/Ffi/LibraryLocator.php', $copy);
        mkdir($root . '/cwd');
        $planted = $root . '/cwd/' . ($kind === 'uppercase' ? strtoupper($name) : $name);
        if ($kind === 'symlink') {
            touch($root . '/outside');
            symlink($root . '/outside', $planted);
        } else {
            touch($planted);
        }

        // With FFI disabled, find() hands a bare name on without asking the loader.
        $code = 'putenv("LADYBUG_LIBRARY");'
            . 'require ' . var_export($copy, true) . ';'
            . 'require ' . var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . 'var_export(' . LibraryLocator::class . '::find());';

        // open_basedir covers the package and the copy; the current directory only in the
        // symlink case, where the target of the link stays outside.
        $ini = ' -d ffi.enable=0';
        if ($openBasedir) {
            $allowed = [\dirname(__DIR__, 3), realpath($root) . '/src'];
            if ($kind === 'symlink') {
                $allowed[] = realpath($root) . '/cwd';
            }
            $ini .= ' -d display_errors=0 -d log_errors=0 -d ' . escapeshellarg('open_basedir=' . implode(PATH_SEPARATOR, $allowed));
        }

        try {
            exec('cd ' . escapeshellarg($root . '/cwd') . ' && '
                . escapeshellarg(PHP_BINARY) . $ini . ' -r ' . escapeshellarg($code), $lines, $exitCode);
        } finally {
            unlink($planted);
            if ($kind === 'symlink') {
                unlink($root . '/outside');
            }
            rmdir($root . '/cwd');
            unlink($copy);
            rmdir($root . '/src/Connector/Ffi');
            rmdir($root . '/src/Connector');
            rmdir($root . '/src');
            rmdir($root);
        }

        $output = implode("\n", $lines);
        self::assertSame(0, $exitCode, $output);

        foreach ($candidates as $candidate) {
            if (str_contains($candidate, '/') && $output === var_export($candidate, true)) {
                self::markTestSkipped('liblbug is installed in a system directory');
            }
        }

        self::assertSame(PHP_OS_FAMILY === 'Darwin' ? 'NULL' : var_export($name, true), $output);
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
        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';
        $code = 'try { new ' . FfiConnector::class . '("liblbug-definitely-not-here.so"); }'
            . 'catch (\Throwable $e) { echo $e->getMessage(); }';

        self::assertStringContainsString('FFI API is restricted', $this->runUnderPreload($autoload, $code));
    }

    /** A non-empty opcache.preload is not enough: the file that calls FFI::cdef() must be in it (#154). */
    public function testFfiIsUnusableInAWebSapiWhenTheLibraryIsNotPreloaded(): void
    {
        $preload = \dirname(__DIR__, 3) . '/vendor/autoload.php';
        $code = 'var_export(' . FfiConnector::class . '::ffiIsUsable());';

        self::assertSame('false', $this->runUnderPreload($preload, $code));
    }

    public function testFfiIsUsableInAWebSapiWhenTheLibraryIsPreloaded(): void
    {
        if (!\extension_loaded('Zend OPcache')) {
            self::markTestSkipped('needs opcache to preload the library');
        }

        $preload = tempnam(sys_get_temp_dir(), 'preload');
        if ($preload === false) {
            self::fail('could not create a temporary file');
        }

        $loader = \dirname(__DIR__, 3) . '/src/Connector/Ffi/LibraryLoader.php';
        file_put_contents($preload, '<?php opcache_compile_file(' . var_export($loader, true) . ');');
        $code = 'var_export(' . FfiConnector::class . '::ffiIsUsable());';

        try {
            self::assertSame('true', $this->runUnderPreload($preload, $code));
        } finally {
            unlink($preload);
        }
    }

    /** Runs $code as a web request (php-cgi) with ffi.enable=preload. */
    private function runUnderPreload(string $preload, string $code): string
    {
        $cgi = PHP_BINDIR . '/php-cgi';
        if (!\extension_loaded('FFI') || !is_executable($cgi)) {
            self::markTestSkipped('needs ext-ffi and php-cgi');
        }

        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = '<?php require_once ' . var_export($autoload, true) . ';' . $code;
        $command = 'printf %s ' . escapeshellarg($script) . ' | ' . escapeshellarg($cgi)
            . ' -q -d ffi.enable=preload -d opcache.enable=1 -d ' . escapeshellarg('opcache.preload=' . $preload);
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $command .= ' -d opcache.preload_user=root';
        }

        return (string) shell_exec($command);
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
