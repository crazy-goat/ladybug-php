<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Connector\Ext\ExtConnector;

/** What the extension keeps between requests of one process. */
final class RequestLifecycleTest extends IntegrationTestCase
{
    /**
     * ext/session calls the save handler's write() after the extension's own request shutdown.
     * A date read there left a cached object behind, and the next request cloned freed memory.
     */
    public function testTemporalValueReadAfterRequestShutdownDoesNotBreakTheNextRequest(): void
    {
        if (!self::connectorUnderTest() instanceof ExtConnector) {
            self::markTestSkipped('Only the extension keeps state in module globals.');
        }
        if (!\extension_loaded('session')) {
            self::markTestSkipped('ext/session is what runs userland code this late.');
        }

        $router = <<<'PHP'
            <?php
            $connection = ladybug_connect($database = ladybug_database_open('', []));
            function day($connection, string $day): string {
                $result = ladybug_query($connection, "RETURN date('$day')");
                return ladybug_result_fetch($result)[0]->format('Y-m-d');
            }
            session_set_save_handler(new class ($connection) implements SessionHandlerInterface {
                public function __construct(private $connection) {}
                public function open(string $path, string $name): bool { return true; }
                public function close(): bool { return true; }
                public function read(string $id): string { return ''; }
                public function write(string $id, string $data): bool { day($this->connection, '2001-02-03'); return true; }
                public function destroy(string $id): bool { return true; }
                public function gc(int $lifetime): int { return 0; }
            }, false);
            session_start();
            $_SESSION['x'] = 1;
            if (!isset($_GET['read'])) {
                echo 'no date';
                return;
            }
            echo day($connection, '1999-12-31');
            PHP;

        $script = (string) tempnam(sys_get_temp_dir(), 'ladybug-router-');
        $log = (string) tempnam(sys_get_temp_dir(), 'ladybug-server-');
        file_put_contents($script, $router);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        // The extension under test is either the one built here or one that php.ini loads.
        $built = \dirname(__DIR__, 2) . '/ext/modules/ladybug.so';
        $load = is_file($built) ? ['-d', "extension={$built}"] : [];
        $environment = getenv();
        // Both requests must reach the same process.
        unset($environment['PHP_CLI_SERVER_WORKERS']);

        $server = null;
        try {
            $server = proc_open(
                [PHP_BINARY, ...$load, '-S', $address, $script],
                [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
                $pipes,
                null,
                $environment,
            );
            self::assertIsResource($server);

            for ($attempt = 0; $attempt < 200; ++$attempt) {
                $probe = @stream_socket_client("tcp://{$address}");
                if ($probe !== false) {
                    fclose($probe);
                    break;
                }
                usleep(50_000);
            }

            $context = stream_context_create(['http' => ['timeout' => 30]]);
            // The first request reads a date only in write(), the later ones in the script too.
            // The freed memory is often still intact in the second, so it takes a third.
            foreach ([['/', 'no date'], ['/?read', '1999-12-31'], ['/?read', '1999-12-31']] as [$path, $expected]) {
                self::assertSame(
                    $expected,
                    @file_get_contents("http://{$address}{$path}", false, $context),
                    "{$path}: " . file_get_contents($log),
                );
            }
        } finally {
            if (\is_resource($server)) {
                proc_terminate($server, 9);
                proc_close($server);
            }
            unlink($script);
            unlink($log);
        }
    }
}
