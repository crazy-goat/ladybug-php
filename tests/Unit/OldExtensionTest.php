<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * An ext-ladybug from before 0.14.0 refuses the enableMultiWrites key. A child process without
 * the extension fakes that refusal, so no old binary is needed.
 */
#[CoversNothing]
final class OldExtensionTest extends TestCase
{
    private const SCRIPT = <<<'PHP'
        namespace Ladybug\Ext {
            class Exception extends \RuntimeException {}
        }

        namespace {
            function ladybug_database_open(string $path, array $config): never
            {
                throw new Ladybug\Ext\Exception('Unknown configuration key "' . array_key_first($config) . '".');
            }

            require $argv[1];

            $connector = (new ReflectionClass(Ladybug\Connector\Ext\ExtConnector::class))->newInstanceWithoutConstructor();
            try {
                $connector->openDatabase('', new Ladybug\Config(...json_decode($argv[2], true)));
            } catch (Ladybug\Exception\ConnectorException $e) {
                echo $e->getMessage();
            }
        }
        PHP;

    #[TestWith(['{"enableMultiWrites":true}', 'too old for Config::$enableMultiWrites'])]
    #[TestWith(['{"enableMultiWrites":false}', 'too old for Config::$enableMultiWrites'])]
    #[TestWith(['{"maxThreads":1}', 'Unknown configuration key "maxThreads".'])]
    public function testTheRefusalOfAnOldExtensionSaysWhatToDo(string $config, string $expected): void
    {
        // -n: no ini file, so an installed ext-ladybug cannot clash with the fake.
        $command = [\PHP_BINARY, '-n', '-r', self::SCRIPT, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php', $config];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process), $output);
        self::assertStringContainsString($expected, $output);
    }
}
