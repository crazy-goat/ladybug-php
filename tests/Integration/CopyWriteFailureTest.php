<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

/**
 * A full disk cuts the temporary file of copyInto(), and liblbug can load a cut last line as a
 * smaller number. A child PHP with a file size limit gets the same short write without root.
 */
final class CopyWriteFailureTest extends IntegrationTestCase
{
    private const REFUSED = 'result=Ladybug\Exception\InvalidArgumentException full=1 rows=0 files=0 calls=0';

    public function testACutNumberIsNotStored(): void
    {
        // The limit falls in the middle of the digits of the only row.
        self::assertSame(self::REFUSED, $this->runChild('[[str_repeat("x", $limit - 10), 77777777777777]]'));
    }

    public function testACutNumberIsNotStoredWithoutAHandlerThatThrows(): void
    {
        self::assertSame(
            self::REFUSED,
            $this->runChild('[[str_repeat("x", $limit - 10), 77777777777777]]', throws: false),
        );
    }

    public function testALimitInTheMiddleOfTheRowsStopsTheCopy(): void
    {
        self::assertSame(
            self::REFUSED,
            $this->runChild('array_map(static fn(int $i): array => ["k$i", 77777777777777], range(1, intdiv($limit, 8)))'),
        );
    }

    public function testAFailedWriteDuringTheRowsStopsTheCopy(): void
    {
        // More than one block, so a write fails before the last row.
        self::assertSame(
            self::REFUSED,
            $this->runChild('array_map(static fn(int $i): array => ["k$i", 77777777777777], range(1, 5000))'),
        );
    }

    public function testACutLargeRowAfterSmallRowsStopsTheCopy(): void
    {
        // The small rows are written in full. The large row is written apart from them.
        self::assertSame(
            self::REFUSED,
            $this->runChild('[["a", 1], ["b", 2], [str_repeat("x", 70000), 3]]'),
        );
    }

    private function runChild(string $rows, bool $throws = true): string
    {
        $code = <<<'PHP'
            require $argv[1];
            $probe = fopen($argv[3] . '.probe', 'wb');
            @fwrite($probe, str_repeat('x', 1 << 20));
            fclose($probe);
            $limit = filesize($argv[3] . '.probe');
            $calls = 0;
            set_error_handler(static function (int $level, string $message) use (&$calls, $argv): bool {
                ++$calls;

                return $argv[4] === '' ? true : throw new ErrorException($message);
            });
            // In memory: the limit is for every file of the process.
            $database = new Ladybug\Database(':memory:', new Ladybug\Config(connector: $argv[2]));
            $connection = $database->connect();
            $connection->run('CREATE NODE TABLE T(s STRING, v INT64, PRIMARY KEY(s))');
            $full = 0;
            try {
                $result = $connection->copyInto('T', ROWS);
            } catch (Throwable $e) {
                $result = $e::class;
                $full = (int) str_contains($e->getMessage(), 'disk can be full');
            }
            $count = $connection->query('MATCH (t:T) RETURN count(*) AS c')->fetchAll()[0]['c'];
            $files = count(glob(sys_get_temp_dir() . '/*'));
            $database->close();
            echo "result={$result} full={$full} rows={$count} files={$files} calls={$calls}";
            PHP;

        $root = \dirname(__DIR__, 2);
        $work = \dirname($this->databasePath());
        $temporary = $work . '/copy';
        self::assertTrue(mkdir($temporary));

        $connector = self::connectorUnderTest()->id();
        $built = $root . '/ext/modules/ladybug.so';
        $load = $connector === 'ext' && is_file($built) ? ['-d', "extension={$built}"] : [];

        // Without the trap, SIGXFSZ stops the process. The unit of ulimit -f differs between
        // shells, so the child measures the limit. macOS removes DYLD_INSERT_LIBRARIES from the
        // environment of /bin/sh, and the child then cannot load an extension built with
        // AddressSanitizer. So the value goes in as $1, and the shell exports it again.
        $shell = 'trap "" XFSZ; ulimit -f 8; '
            . '[ -z "$1" ] || export DYLD_INSERT_LIBRARIES="$1"; shift; exec "$@"';

        $process = proc_open(
            [
                'sh', '-c', $shell, 'sh', (string) getenv('DYLD_INSERT_LIBRARIES'),
                PHP_BINARY, ...$load,
                '-d', "sys_temp_dir={$temporary}",
                '-r', str_replace('ROWS', $rows, $code), '--',
                $root . '/vendor/autoload.php', $connector, $work . '/limit', $throws ? '1' : '',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        // The child writes little, so reading one pipe after the other cannot block.
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output);
        rmdir($temporary);

        return $output;
    }
}
