<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

/**
 * "@" does not keep a warning from the handler of set_error_handler(). Every case runs in a child
 * PHP with open_basedir and a handler that throws.
 */
final class OpenBasedirTest extends IntegrationTestCase
{
    public function testAnOpenAndACopyDoNotCallTheHandler(): void
    {
        self::assertSame('find=found diagnostics=ok open=ok copied=1 calls=0', $this->runChild());
    }

    public function testAnUnusableTemporaryDirectoryIsAnExceptionOfTheLibrary(): void
    {
        self::assertSame(
            'find=found diagnostics=ok open=ok copied=Ladybug\Exception\InvalidArgumentException calls=0',
            $this->runChild(temporary: \dirname(__DIR__)),
        );
    }

    public function testAnUnusableLibraryPathIsAConnectorException(): void
    {
        if (self::connectorUnderTest()->id() !== 'ffi') {
            self::markTestSkipped('Only the FFI connector looks for a library.');
        }

        self::assertSame(
            'find=none diagnostics=ok open=Ladybug\Exception\ConnectorException calls=0',
            $this->runChild(library: __DIR__ . '/../liblbug-missing.so'),
        );
    }

    /**
     * open_basedir has neither lib/ nor /proc, so each path there gives a warning. The dynamic
     * loader finds liblbug by its bare name.
     */
    private function runChild(?string $temporary = null, ?string $library = null): string
    {
        $code = <<<'PHP'
            require $argv[1];
            $calls = 0;
            set_error_handler(static function (int $level, string $message) use (&$calls): never {
                ++$calls;
                throw new ErrorException($message);
            });
            $connector = $argv[2];
            try {
                if ($connector === 'ffi') {
                    echo 'find=', Ladybug\Connector\Ffi\LibraryLocator::find() === null ? 'none' : 'found';
                } else {
                    echo 'find=found';
                }
                Ladybug\Connector\ConnectorFactory::diagnostics();
                echo ' diagnostics=ok';
                try {
                    $database = new Ladybug\Database($argv[3], new Ladybug\Config(connector: $connector));
                    $connection = $database->connect();
                    $connection->run('CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
                    echo ' open=ok';
                    try {
                        $copied = $connection->copyInto('T', [['id' => 1]]);
                        echo ' copied=', $copied;
                    } catch (Ladybug\Exception\LadybugException $e) {
                        echo ' copied=', $e::class;
                    }
                    $database->close();
                } catch (Ladybug\Exception\ConnectorException $e) {
                    echo ' open=', $e::class;
                }
            } catch (ErrorException $e) {
                echo ' handler: ', $e->getMessage();
            }
            echo " calls={$calls}";
            PHP;

        $root = \dirname(__DIR__, 2);
        $work = (string) realpath(\dirname($this->databasePath()));
        $connector = self::connectorUnderTest()->id();
        $built = $root . '/ext/modules/ladybug.so';
        $load = $connector === 'ext' && is_file($built) ? ['-d', "extension={$built}"] : [];

        $environment = getenv();
        unset($environment['LADYBUG_LIBRARY']);
        $environment['LD_LIBRARY_PATH'] = $environment['DYLD_LIBRARY_PATH'] = $root . '/lib';
        if ($library !== null) {
            $environment['LADYBUG_LIBRARY'] = $library;
        }

        $process = proc_open(
            [
                PHP_BINARY, ...$load,
                '-d', 'open_basedir=' . implode(PATH_SEPARATOR, [$root . '/src', $root . '/vendor', $work]),
                '-d', 'sys_temp_dir=' . ($temporary ?? $work),
                '-r', $code, '--', $root . '/vendor/autoload.php', $connector, $work . '/basedir.db',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $work,
            $environment,
        );
        self::assertIsResource($process);
        // The child writes little, so reading one pipe after the other cannot block.
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output);

        return $output;
    }
}
