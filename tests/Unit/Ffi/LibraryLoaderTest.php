<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit\Ffi;

use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\LibraryLoader;
use Ladybug\Connector\Ffi\LibraryLocator;
use Ladybug\Exception\ConnectorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LibraryLoader::class)]
final class LibraryLoaderTest extends TestCase
{
    /** Two copies segfault on Linux (#189). The refusal comes before the load, so this process survives. */
    public function testASecondLiblbugFileIsRefusedOnLinux(): void
    {
        $library = LibraryLocator::find();
        if (PHP_OS_FAMILY !== 'Linux' || $library === null || !str_contains($library, '/') || !FfiConnector::ffiIsUsable()) {
            self::markTestSkipped('needs Linux, ext-ffi and a liblbug file');
        }

        new FfiConnector($library);

        $copy = tempnam(sys_get_temp_dir(), 'liblbug');
        if ($copy === false) {
            self::fail('could not create a temporary file');
        }

        try {
            copy($library, $copy);

            // The file that is already loaded stays allowed.
            self::assertNull(LibraryLoader::refusal($library));

            $this->expectException(ConnectorException::class);
            $this->expectExceptionMessageMatches('/Refusing to load liblbug from/');

            new FfiConnector($copy);
        } finally {
            unlink($copy);
        }
    }

    /** The default search, LADYBUG_LIBRARY and libraryPath: the health check says what an open does (#189). */
    public function testEverySourceOfARefusedFileIsReportedAsNotReady(): void
    {
        $output = $this->runInFreshProcess(<<<'PHP'
            new Ffi\FfiConnector($copy('liblbug.so'));
            $show = static function (?Config $config): void {
                $ffi = ConnectorFactory::diagnostics($config)['ffi'];
                echo var_export($ffi['available'], true), ' ', $ffi['detail'], "\n";
                try {
                    ConnectorFactory::create(($config ?? new Config())->with(connector: 'ffi'));
                    echo "opened\n";
                } catch (ConnectorException $e) {
                    echo "refused\n";
                }
            };
            $show(null);
            echo in_array('ffi', ConnectorFactory::availableIds(), true) ? 'listed' : 'not listed', "\n";
            putenv('LADYBUG_LIBRARY=' . $library);
            $show(null);
            putenv('LADYBUG_LIBRARY');
            $show(new Config(libraryPath: $copy('other.so')));
            PHP);

        [$search, $searchOpen, $listed, $env, $envOpen, $path, $pathOpen] = explode("\n", $output);
        foreach ([$search, $env, $path] as $line) {
            self::assertStringStartsWith('false Refusing to load liblbug from ', $line);
            self::assertStringContainsString('/liblbug.so), and two different copies', $line);
        }
        self::assertSame(['refused', 'not listed', 'refused', 'refused'], [$searchOpen, $listed, $envOpen, $pathOpen]);
        self::assertStringContainsString('Set LADYBUG_LIBRARY or Config::$libraryPath to ', $search);
        self::assertStringContainsString('Point LADYBUG_LIBRARY (or Config::$libraryPath, which wins over it) at ', $env);
        self::assertStringContainsString('or remove it', $path);
    }

    public function testABareNameThatDoesNotExistIsNotCalledASecondCopy(): void
    {
        $output = $this->runInFreshProcess(<<<'PHP'
            new Ffi\FfiConnector($library);
            try {
                new Ffi\FfiConnector('liblbug-definitely-not-here.so');
            } catch (ConnectorException $e) {
                echo $e->getMessage();
            }
            PHP);

        self::assertStringStartsWith('Cannot load liblbug "liblbug-definitely-not-here.so"', $output);
        self::assertStringNotContainsString('two different copies', $output);
    }

    public function testACopyWithAnotherFileNameIsRememberedAsLoaded(): void
    {
        $output = $this->runInFreshProcess(<<<'PHP'
            new Ffi\FfiConnector($copy('copy.bin'));
            try {
                new Ffi\FfiConnector($library);
                echo 'opened';
            } catch (ConnectorException $e) {
                echo $e->getMessage();
            }
            PHP);

        self::assertStringStartsWith('Refusing to load liblbug from ', $output);
        self::assertStringContainsString('/copy.bin)', $output);
    }

    /** A probe loads any shared library, which must not make it count as the loaded liblbug (#189). */
    public function testAWrongBareNameDoesNotBlockTheRealLibrary(): void
    {
        $output = $this->runInFreshProcess(<<<'PHP'
            $wrong = new Config(libraryPath: 'libm.so.6');
            ConnectorFactory::diagnostics($wrong);
            putenv('LADYBUG_LIBRARY=libm.so.6');
            ConnectorFactory::diagnostics();
            ConnectorFactory::availableIds();
            Ffi\FfiConnector::isAvailable();
            putenv('LADYBUG_LIBRARY');
            try {
                ConnectorFactory::create($wrong);
            } catch (ConnectorException $e) {
                echo 'failed, ';
            }
            echo ConnectorFactory::create(new Config(libraryPath: $library))->id();
            PHP);

        self::assertSame('failed, ffi', $output);
    }

    /**
     * Runs $code where no liblbug is loaded yet. It gets $library, the file of the default search,
     * and $copy($name), which makes another copy of it.
     */
    private function runInFreshProcess(string $code): string
    {
        $library = LibraryLocator::find();
        if (PHP_OS_FAMILY !== 'Linux' || $library === null || !str_contains($library, '/') || !FfiConnector::ffiIsUsable()) {
            self::markTestSkipped('needs Linux, ext-ffi and a liblbug file');
        }

        $directory = sys_get_temp_dir() . '/ladybug-loader-' . bin2hex(random_bytes(8));
        mkdir($directory, 0o700);
        $script = 'require ' . var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . 'use Ladybug\Config; use Ladybug\Connector\ConnectorFactory; use Ladybug\Connector\Ffi;'
            . 'use Ladybug\Exception\ConnectorException;'
            . 'putenv("LADYBUG_LIBRARY"); putenv("LADYBUG_CONNECTOR");'
            . '$library = Ffi\LibraryLocator::find();'
            . '$copy = static function (string $name) use ($library): string {'
            . ' $to = ' . var_export($directory, true) . ' . "/" . $name; copy($library, $to); return $to; };'
            . $code;

        try {
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $lines, $exitCode);
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }

        $output = implode("\n", $lines);
        self::assertSame(0, $exitCode, $output);

        return $output;
    }
}
