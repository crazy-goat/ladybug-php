<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use PHPUnit\Framework\Attributes\TestWith;

/**
 * Values that made liblbug stop the process. Every open runs in a child PHP, so that a missing
 * check fails one test and not the whole run.
 */
final class OpenLimitTest extends IntegrationTestCase
{
    private const NAME_LIMIT = 240;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        // The real path: the macOS temporary directory is behind a symbolic link.
        $this->directory = (string) realpath(\dirname($this->databasePath()));
    }

    #[TestWith(['a'])]
    #[TestWith(['é'])]
    #[TestWith(['€'])]
    #[TestWith(['😀'])]
    public function testTheLongestFileNameWorksAndOneMoreIsRefused(string $character): void
    {
        $units = \PHP_OS_FAMILY === 'Darwin' ? ($character === '😀' ? 2 : 1) : \strlen($character);
        $name = str_repeat($character, intdiv(self::NAME_LIMIT, $units));
        $name .= str_repeat('a', self::NAME_LIMIT % $units);
        $directory = $this->limitsDirectory();

        self::assertSame('opened', $this->openInChild($directory . '/' . $name));
        self::assertStringContainsString(
            'the file name in the path is 241 ' . (\PHP_OS_FAMILY === 'Darwin' ? 'UTF-16 units' : 'bytes')
            . ' long and the limit is 240.',
            $this->openInChild($directory . '/' . $name . 'a'),
        );
    }

    public function testADirectoryNameAboveTheLimitIsRefused(): void
    {
        $directory = $this->limitsDirectory() . '/' . str_repeat('d', 255);
        mkdir($directory);

        self::assertSame('opened', $this->openInChild($directory . '/db'));
        self::assertStringContainsString(
            'a directory name in the path is 256',
            $this->openInChild($directory . 'd/db'),
        );
        self::assertStringContainsString(
            'a directory name in the path is 256',
            $this->openInChild($directory . 'd/'),
        );
    }

    public function testTheLongestPathWorksAndOneMoreByteIsRefused(): void
    {
        $limit = \PHP_MAXPATHLEN - 16;
        $directory = $this->deepDirectory($limit - 100);
        $name = str_repeat('n', $limit - \strlen($directory) - 1);

        self::assertSame('opened', $this->openInChild($directory . '/' . $name));
        self::assertStringContainsString(
            \sprintf('the full path is %d bytes long and the limit is %d.', $limit + 1, $limit),
            $this->openInChild($directory . '/' . $name . 'n'),
        );
        // The same file, named from the working directory.
        self::assertSame('opened', $this->openInChild($name, $directory));
        self::assertStringContainsString('the full path is', $this->openInChild($name . 'n', $directory));
        // And from the home directory.
        self::assertSame('opened', $this->openInChild('~/' . $name, home: $directory));
        self::assertStringContainsString('the full path is', $this->openInChild('~/' . $name . 'n', home: $directory));
    }

    /** liblbug removes these parts from the text before it opens the file. */
    public function testAPathThatIsShortAfterNormalisationStillOpens(): void
    {
        $directory = $this->limitsDirectory();

        self::assertSame('opened', $this->openInChild($directory . str_repeat('/.', \PHP_MAXPATHLEN) . '/a'));
        self::assertSame('opened', $this->openInChild($directory . str_repeat('/', \PHP_MAXPATHLEN) . 'b'));
        self::assertSame('opened', $this->openInChild($directory . '/' . str_repeat('x', 300) . '/../c'));
    }

    #[TestWith(['bufferPoolSize', 8_796_093_022_208])]
    #[TestWith(['maxThreads', 4096])]
    public function testAConfigValueAboveItsLimitIsRefused(string $field, int $limit): void
    {
        foreach ([$limit + 1, \PHP_INT_MAX] as $value) {
            self::assertStringContainsString(
                "Config field \"{$field}\" cannot be above {$limit}, got {$value}.",
                $this->openInChild(':memory:', config: [$field => $value]),
            );
        }
    }

    /**
     * A pool at its limit needs 16 GB of memory to open, so the large pool here is smaller.
     * The other two sizes need no limit: liblbug takes them or returns an error.
     */
    #[TestWith(['bufferPoolSize', 1 << 34])]
    #[TestWith(['maxThreads', 4096])]
    #[TestWith(['checkpointThreshold', \PHP_INT_MAX])]
    public function testALargeConfigValueStillOpens(string $field, int $value): void
    {
        self::assertSame('opened', $this->openInChild(':memory:', config: [$field => $value]));
    }

    public function testAHugeMaxDbSizeIsAnErrorOfTheLibrary(): void
    {
        self::assertStringContainsString(
            'Could not open the database',
            $this->openInChild(':memory:', config: ['maxDbSize' => 1 << 62]),
        );
    }

    /**
     * Opens the path in a child PHP on the connector under test.
     *
     * @param array<string, int> $config
     *
     * @return string "opened", or the message of the library's exception
     */
    private function openInChild(string $path, ?string $cwd = null, ?string $home = null, array $config = []): string
    {
        $code = <<<'PHP'
            require $argv[1];
            [$path, $config, $connector] = json_decode($argv[2], true);
            try {
                $database = new Ladybug\Database($path, new Ladybug\Config(...$config, connector: $connector));
                $database->connect()->run('CREATE NODE TABLE IF NOT EXISTS T(id INT64, PRIMARY KEY(id))');
                $database->close();
                echo 'opened';
            } catch (Ladybug\Exception\LadybugException $e) {
                echo $e->getMessage();
            }
            PHP;

        $environment = getenv();
        if ($home !== null) {
            $environment['HOME'] = $home;
        }

        $connector = self::connectorUnderTest()->id();
        $built = \dirname(__DIR__, 2) . '/ext/modules/ladybug.so';
        $load = $connector === 'ext' && is_file($built) ? ['-d', "extension={$built}"] : [];

        $process = proc_open(
            [
                PHP_BINARY, ...$load, '-r', $code, '--',
                \dirname(__DIR__, 2) . '/vendor/autoload.php',
                json_encode([$path, $config, $connector], JSON_THROW_ON_ERROR),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $environment,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $output . $errors);

        return $output;
    }

    private function limitsDirectory(): string
    {
        $directory = $this->directory . '/limits';
        if (!is_dir($directory)) {
            mkdir($directory);
        }

        return $directory;
    }

    /** A new directory whose path has about $length bytes. */
    private function deepDirectory(int $length): string
    {
        $directory = $this->limitsDirectory();
        while (\strlen($directory) < $length) {
            $directory .= '/' . str_repeat('d', min(100, max(1, $length - \strlen($directory) - 1)));
        }
        mkdir($directory, 0o777, true);

        return $directory;
    }
}
