<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Connector\Ext\ExtConnector;

/** What the extension keeps between requests of one process. */
final class RequestLifecycleTest extends IntegrationTestCase
{
    /**
     * With session.auto_start, ext/session unserializes the session in its RINIT, before the
     * extension's. What the last request cached after RSHUTDOWN was still there, freed.
     */
    public function testValuesReadBeforeRequestStartupDoNotUseTheLastRequest(): void
    {
        $this->requireExtension();
        if (!\extension_loaded('Zend OPcache')) {
            self::markTestSkipped('The session class must exist during RINIT, which takes opcache.preload.');
        }

        // A date for the cached epoch object, a node for a cached userland class entry.
        $preload = <<<'PHP'
            <?php
            class LadybugProbe {
                public string $read = '';
                public function __serialize(): array { return ['read' => self::read()]; }
                public function __unserialize(array $data): void { $this->read = self::read() . ' after ' . $data['read']; }
                public static function read(): string {
                    require_once getenv('LADYBUG_AUTOLOAD');
                    $connection = ladybug_connect($database = ladybug_database_open('', []));
                    ladybug_query($connection, 'CREATE NODE TABLE P(id INT64, PRIMARY KEY(id))');
                    ladybug_query($connection, 'CREATE (:P {id: 1})');
                    $result = ladybug_query($connection, "MATCH (p:P) RETURN date('2001-02-03'), p");
                    [$date, $node] = ladybug_result_fetch($result);
                    return $date->format('Y-m-d') . ' ' . $node->label;
                }
            }
            PHP;
        $router = <<<'PHP'
            <?php
            echo isset($_SESSION['probe']) ? $_SESSION['probe']->read : 'new';
            $_SESSION['probe'] = new LadybugProbe();
            PHP;

        $preloadScript = $this->temporaryFile($preload);
        $sessions = $preloadScript . '.sessions';
        mkdir($sessions);
        $options = [
            '-d', 'session.auto_start=1',
            '-d', "session.save_path={$sessions}",
            // The test chooses the session id itself. PHP 8.6 rejects such an id by default.
            '-d', 'session.use_strict_mode=0',
            '-d', 'opcache.enable=1',
            '-d', "opcache.preload={$preloadScript}",
        ];
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            array_push($options, '-d', 'opcache.preload_user=root');
        }

        $again = '2001-02-03 P after 2001-02-03 P';
        try {
            $this->assertResponses($router, $options, [['/', 'new'], ['/', $again], ['/', $again]]);
        } finally {
            array_map(unlink(...), glob("{$sessions}/*") ?: []);
            rmdir($sessions);
            unlink($preloadScript);
        }
    }

    /**
     * ext/session calls the save handler's write() after the extension's own request shutdown.
     * A date read there left a cached object behind, and the next request cloned freed memory.
     */
    public function testTemporalValueReadAfterRequestShutdownDoesNotBreakTheNextRequest(): void
    {
        $this->requireExtension();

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
                public function create_sid(): string { return 'ladybug'; }
                public function validateId(string $id): bool { return true; }
            }, false);
            session_start();
            $_SESSION['x'] = 1;
            if (!isset($_GET['read'])) {
                echo 'no date';
                return;
            }
            echo day($connection, '1999-12-31');
            PHP;

        // The first request reads a date only in write(), the later ones in the script too.
        // The freed memory is often still intact in the second, so it takes a third.
        $this->assertResponses($router, [], [['/', 'no date'], ['/?read', '1999-12-31'], ['/?read', '1999-12-31']]);
    }

    private function requireExtension(): void
    {
        if (!self::connectorUnderTest() instanceof ExtConnector) {
            self::markTestSkipped('Only the extension keeps state in module globals.');
        }
        if (!\extension_loaded('session')) {
            self::markTestSkipped('ext/session is what runs userland code outside the request.');
        }
    }

    private function temporaryFile(string $content): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'ladybug-server-');
        file_put_contents($file, $content);

        return $file;
    }

    /**
     * Sends the requests to one built-in server process, which is always stopped afterwards.
     *
     * @param list<string>                $options  ini settings of the server
     * @param list<array{string, string}> $requests path and expected response
     */
    private function assertResponses(string $router, array $options, array $requests): void
    {
        $script = $this->temporaryFile($router);
        $log = $this->temporaryFile('');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        // The extension under test is either the one built here or one that php.ini loads.
        $built = \dirname(__DIR__, 2) . '/ext/modules/ladybug.so';
        $load = is_file($built) ? ['-d', "extension={$built}"] : [];
        $environment = getenv();
        $environment['LADYBUG_AUTOLOAD'] = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        // All requests must reach the same process.
        unset($environment['PHP_CLI_SERVER_WORKERS']);

        $server = null;
        try {
            $server = proc_open(
                [PHP_BINARY, ...$load, ...$options, '-S', $address, $script],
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

            $context = stream_context_create(['http' => ['timeout' => 30, 'header' => 'Cookie: PHPSESSID=ladybug']]);
            foreach ($requests as [$path, $expected]) {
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
