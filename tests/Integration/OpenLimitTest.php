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

    private const READ_ONLY_NAME_LIMIT = 232;

    /** Seconds. A missing check can also make the open hang. */
    private const TIMEOUT = 30;

    private const LOOP = 'the path has a symbolic link loop or more than %d symbolic links.';

    private string $directory;

    private const DENIED = 'a directory in the path has no search permission.';

    /** @var list<string> */
    private array $links = [];

    /** @var list<string> */
    private array $locked = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The real path: the macOS temporary directory is behind a symbolic link.
        $this->directory = (string) realpath(\dirname($this->databasePath()));
    }

    protected function tearDown(): void
    {
        // First: nothing below such a directory can be removed.
        foreach ($this->locked as $directory) {
            chmod($directory, 0o700);
        }
        $this->locked = [];

        // Before the parent: the directory iterator of PHP 8.2 and 8.3 cannot remove a link loop.
        foreach ($this->links as $link) {
            unlink($link);
        }
        $this->links = [];

        // Not with PHP: the directory iterator of PHP 8.3 on macOS cuts a name after 255 bytes, and
        // 240 characters need up to 720.
        if (($this->directory ?? '') !== '') {
            exec('rm -rf ' . escapeshellarg($this->directory . '/limits'));
        }

        parent::tearDown();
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

    public function testAReadOnlyOpenHasALowerFileNameLimit(): void
    {
        $directory = $this->limitsDirectory();
        $path = $directory . '/' . str_repeat('a', self::READ_ONLY_NAME_LIMIT);

        self::assertSame('opened', $this->openInChild($path));
        self::assertSame('opened', $this->openInChild($path, readOnly: true));
        self::assertSame('opened', $this->openInChild($path . 'a'));
        self::assertStringContainsString(
            'long and the limit is 232.',
            $this->openInChild($path . 'a', readOnly: true),
        );
    }

    public function testAReadOnlyOpenHasALowerPathLimit(): void
    {
        $limit = \PHP_MAXPATHLEN - 24;
        $directory = $this->deepDirectory($limit - 100);
        $path = $directory . '/' . str_repeat('n', $limit - \strlen($directory) - 1);

        self::assertSame('opened', $this->openInChild($path));
        self::assertSame('opened', $this->openInChild($path, readOnly: true));
        self::assertSame('opened', $this->openInChild($path . 'n'));
        self::assertStringContainsString(
            \sprintf('the full path is %d bytes long and the limit is %d.', $limit + 1, $limit),
            $this->openInChild($path . 'n', readOnly: true),
        );
    }

    public function testARelativePathWithoutAWorkingDirectoryIsRefused(): void
    {
        $directory = $this->limitsDirectory() . '/gone';
        mkdir($directory);

        self::assertStringContainsString(
            'the working directory cannot be read',
            $this->openInChild('db', $directory, removeCwd: true),
        );
    }

    public function testMacOsCountsThePathBehindASymbolicLink(): void
    {
        if (\PHP_OS_FAMILY !== 'Darwin') {
            self::markTestSkipped('Linux counts the path as it is written.');
        }

        $limit = \PHP_MAXPATHLEN - 16;
        $directory = $this->deepDirectory($limit - 100);
        $name = str_repeat('n', $limit - \strlen($directory) - 1);
        $link = $this->limitsDirectory() . '/link';
        symlink($directory, $link);

        self::assertSame('opened', $this->openInChild($link . '/' . $name));
        self::assertStringContainsString(
            'the full path is',
            $this->openInChild($link . '/' . $name . 'n'),
        );
        // A missing directory behind the link, which realpath() cannot resolve.
        self::assertStringContainsString(
            'the full path is',
            $this->openInChild($link . '/' . str_repeat('m', 100) . '/db'),
        );
    }

    public function testASymbolicLinkLoopIsRefused(): void
    {
        $directory = $this->limitsDirectory();
        $this->link('self', $directory . '/self');
        $this->link('second', $directory . '/first');
        $this->link('first', $directory . '/second');
        $this->link($directory . '/absolute', $directory . '/absolute');

        $message = \sprintf(self::LOOP, self::linkLimit());
        foreach (['self', 'self/db', 'self/', 'first', 'second/db', 'absolute'] as $name) {
            self::assertStringContainsString($message, $this->openInChild($directory . '/' . $name), $name);
        }
        self::assertStringContainsString($message, $this->openInChild('self', $directory));
        self::assertStringContainsString($message, $this->openInChild('~/self', home: $directory));
    }

    /** The kernel counts the links of the whole path, not of one name. */
    public function testTheLongestLinkChainWorksAndOneMoreLinkIsRefused(): void
    {
        $directory = $this->limitsDirectory();
        $limit = self::linkLimit();
        $message = \sprintf(self::LOOP, $limit);
        mkdir($directory . '/target');
        $files = $this->chain($directory . '/file', 'target/db', $limit + 1);
        $directories = $this->chain($directory . '/dir', 'target', $limit + 1);

        self::assertSame('opened', $this->openInChild($files[$limit - 1]));
        self::assertStringContainsString($message, $this->openInChild($files[$limit]));
        self::assertSame('opened', $this->openInChild($directories[$limit - 1] . '/db'));
        self::assertStringContainsString($message, $this->openInChild($directories[$limit] . '/db'));

        // Two names share the count: a relative link to a directory, then links to the file.
        $inner = $this->chain($directory . '/target/inner', 'db', 13);
        self::assertSame('opened', $this->openInChild($directories[$limit - 14] . '/' . basename($inner[12])));
        self::assertStringContainsString(
            $message,
            $this->openInChild($directories[$limit - 13] . '/' . basename($inner[12])),
        );
    }

    public function testALinkTargetWithDotsFollowsTheLinkBeforeIt(): void
    {
        $directory = $this->limitsDirectory();
        mkdir($directory . '/a/b', 0o777, true);
        $this->link('a/b', $directory . '/deep');
        // "deep/.." is "a" and not the directory of "deep", so this is not a loop.
        $this->link('deep/../db', $directory . '/db');
        // The same text in the path: liblbug removes "deep/.." before it follows a link.
        $this->link('loop', $directory . '/loop');

        self::assertSame('opened', $this->openInChild($directory . '/db'));
        self::assertFileExists($directory . '/a/db');
        self::assertSame('opened', $this->openInChild($directory . '/loop/../c'));
    }

    public function testADanglingSymbolicLinkStillOpens(): void
    {
        $directory = $this->limitsDirectory();
        $this->link('new', $directory . '/dangling');

        self::assertSame('opened', $this->openInChild($directory . '/dangling'));
        self::assertFileExists($directory . '/new');

        // liblbug does not make a directory, and returns an error.
        $this->link('missing/new', $directory . '/nowhere');
        self::assertStringContainsString('Could not open the database', $this->openInChild($directory . '/nowhere'));
    }

    /** "@" does not keep a warning from the handler of set_error_handler(). */
    #[TestWith(['throws'])]
    #[TestWith(['counts'])]
    #[TestWith(['none'])]
    public function testTheCheckLeavesTheErrorStateOfTheCallerAlone(string $handler): void
    {
        $directory = $this->limitsDirectory();
        $this->link('new', $directory . '/link');
        $this->link('self', $directory . '/self');
        $untouched = ' calls=0 last=before handler=kept';

        self::assertSame('opened' . $untouched, $this->openInChild($directory . '/db', errorHandler: $handler));
        self::assertSame('opened' . $untouched, $this->openInChild($directory . '/link', errorHandler: $handler));
        $refused = $this->openInChild($directory . '/self', errorHandler: $handler);
        self::assertStringContainsString(\sprintf(self::LOOP, self::linkLimit()), $refused);
        self::assertStringEndsWith($untouched, $refused);
        // Each name of these paths is outside open_basedir, so PHP warns for it.
        $basedir = \dirname(__DIR__, 2);
        foreach (['/db', '/link'] as $name) {
            self::assertSame(
                'opened' . $untouched,
                $this->openInChild($directory . $name, errorHandler: $handler, openBasedir: $basedir),
            );
        }
    }

    public function testALongNameInALinkTargetIsRefused(): void
    {
        $directory = $this->limitsDirectory();
        $this->link(str_repeat('a', 255), $directory . '/long');
        $this->link(str_repeat('a', 256), $directory . '/longer');
        $message = 'a name in the target of a symbolic link is 256 '
            . (\PHP_OS_FAMILY === 'Darwin' ? 'UTF-16 units' : 'bytes') . ' long and the limit is 255.';

        self::assertSame('opened', $this->openInChild($directory . '/long'));
        self::assertStringContainsString($message, $this->openInChild($directory . '/longer'));
        self::assertStringContainsString($message, $this->openInChild($directory . '/longer/db'));
    }

    /** liblbug stops the process when it cannot look up a name. */
    #[TestWith([0o000])]
    #[TestWith([0o444])]
    #[TestWith([0o666])]
    public function testAPathThroughADirectoryWithoutSearchPermissionIsRefused(int $mode): void
    {
        $directory = $this->limitsDirectory();
        mkdir($directory . '/locked/sub', 0o777, true);
        self::assertSame('opened', $this->openInChild($directory . '/locked/db'));
        $this->lock($directory . '/locked', $mode);

        foreach (['db', 'new', 'sub/db', 'sub/', 'missing/db'] as $name) {
            self::assertStringContainsString(self::DENIED, $this->openInChild($directory . '/locked/' . $name), $name);
        }
        self::assertStringContainsString(self::DENIED, $this->openInChild($directory . '/locked/db', readOnly: true));
        self::assertStringContainsString(self::DENIED, $this->openInChild('locked/db', $directory));
        self::assertStringContainsString(self::DENIED, $this->openInChild('~/db', home: $directory . '/locked'));
    }

    public function testALinkThroughADirectoryWithoutSearchPermissionIsRefused(): void
    {
        $directory = $this->limitsDirectory();
        mkdir($directory . '/locked/in', 0o777, true);
        mkdir($directory . '/ok');
        $this->link($directory . '/locked/in/db', $directory . '/absolute');
        $this->link('locked/in/db', $directory . '/relative');
        $this->link('locked/in', $directory . '/directory');
        $this->link('locked/in/../../ok/db', $directory . '/through');
        $this->link($directory . '/ok/db', $directory . '/locked/out');
        $this->lock($directory . '/locked', 0o666);

        foreach (['absolute', 'relative', 'directory/db', 'through', 'locked/out'] as $name) {
            self::assertStringContainsString(self::DENIED, $this->openInChild($directory . '/' . $name), $name);
        }
        // The kernel looks up "." and ".." of a link target in the directory before it.
        $this->link('locked/../ok/db', $directory . '/parent');
        $this->link('locked/./../ok/db', $directory . '/current');
        $this->link('locked/..', $directory . '/up');
        $this->link('locked/.', $directory . '/itself');

        foreach (['parent', 'current', 'up/ok/db', 'itself'] as $name) {
            self::assertStringContainsString(self::DENIED, $this->openInChild($directory . '/' . $name), $name);
        }
        // liblbug removes "locked/.." from the text, so it does not look into "locked".
        self::assertSame('opened', $this->openInChild($directory . '/locked/../ok/db'));
    }

    public function testDotsInALinkTargetNeedOnlySearchPermission(): void
    {
        $directory = $this->limitsDirectory();
        mkdir($directory . '/locked');
        mkdir($directory . '/ok');
        $this->link('locked/../ok/db', $directory . '/parent');
        $this->link('locked/./../ok/db', $directory . '/current');
        $this->lock($directory . '/locked', 0o111);

        self::assertSame('opened', $this->openInChild($directory . '/parent'));
        self::assertSame('opened', $this->openInChild($directory . '/current'));
    }

    /** Search permission is enough: the check must not ask for more. */
    #[TestWith([0o111])]
    #[TestWith([0o100])]
    #[TestWith([0o500])]
    public function testADirectoryThatIsOnlySearchableStillOpens(int $mode): void
    {
        $directory = $this->limitsDirectory();
        mkdir($directory . '/locked/sub', 0o777, true);
        self::assertSame('opened', $this->openInChild($directory . '/locked/db'));
        self::assertSame('opened', $this->openInChild($directory . '/locked/sub/db'));
        $this->lock($directory . '/locked', $mode);

        self::assertSame('opened', $this->openInChild($directory . '/locked/db'));
        self::assertSame('opened', $this->openInChild($directory . '/locked/db', readOnly: true));
        self::assertSame('opened', $this->openInChild($directory . '/locked/sub/db'));
        self::assertSame('opened', $this->openInChild('locked/db', $directory));
    }

    public function testMacOsOpensALinkThatCannotBeRead(): void
    {
        if (\PHP_OS_FAMILY !== 'Darwin') {
            self::markTestSkipped('Linux has no permissions on a symbolic link.');
        }

        $directory = $this->limitsDirectory();
        mkdir($directory . '/locked');
        $this->link('new', $directory . '/unreadable');
        $this->link('locked/db', $directory . '/denied');
        exec('chmod -h 000 ' . escapeshellarg($directory . '/unreadable') . ' ' . escapeshellarg($directory . '/denied'));
        $this->lock($directory . '/locked', 0o666);

        self::assertSame('opened', $this->openInChild($directory . '/unreadable'));
        self::assertStringContainsString(self::DENIED, $this->openInChild($directory . '/denied'));
    }

    /**
     * Small values: ConfigTest checks the limits themselves, without the memory and the threads
     * that a value at its limit takes. liblbug takes any checkpointThreshold.
     */
    #[TestWith(['bufferPoolSize', 1 << 30])]
    #[TestWith(['maxThreads', 8])]
    #[TestWith(['checkpointThreshold', \PHP_INT_MAX])]
    public function testAConfigValueWithinItsLimitOpens(string $field, int $value): void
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
     * Opens the path in a child PHP on the connector under test. A read-only open reads an existing
     * database.
     *
     * @param array<string, int> $config
     *
     * With $errorHandler, the answer also says what the open did to the errors of the caller: how
     * often it called the handler, the message of error_get_last() and whether the handler of the
     * caller is still active. "none" sets no handler.
     *
     * @return string "opened", or the message of the library's exception
     */
    private function openInChild(
        string $path,
        ?string $cwd = null,
        ?string $home = null,
        array $config = [],
        bool $readOnly = false,
        bool $removeCwd = false,
        ?string $errorHandler = null,
        ?string $openBasedir = null,
    ): string {
        $code = <<<'PHP'
            require $argv[1];
            [$path, $config, $connector, $readOnly, $removeCwd, $errorHandler] = json_decode($argv[2], true);
            // Loaded before the working directory goes away.
            class_exists(Ladybug\Database::class);
            if ($removeCwd) {
                rmdir(getcwd());
            }
            $calls = 0;
            $handler = null;
            if ($errorHandler !== null) {
                @trigger_error('before');
                if ($errorHandler !== 'none') {
                    $handler = static function (int $level, string $message) use (&$calls, $errorHandler): bool {
                        ++$calls;

                        return $errorHandler === 'throws' ? throw new ErrorException($message) : true;
                    };
                    set_error_handler($handler);
                }
            }
            try {
                $database = new Ladybug\Database($path, new Ladybug\Config(...$config, readOnly: $readOnly, connector: $connector));
                $database->connect()->run($readOnly ? 'MATCH (t:T) RETURN t.id' : 'CREATE NODE TABLE IF NOT EXISTS T(id INT64, PRIMARY KEY(id))');
                $database->close();
                echo 'opened';
            } catch (Ladybug\Exception\LadybugException $e) {
                echo $e->getMessage();
            }
            if ($errorHandler !== null) {
                $kept = set_error_handler(null) === $handler ? 'kept' : 'lost';
                echo " calls={$calls} last=", error_get_last()['message'] ?? '', " handler={$kept}";
            }
            PHP;

        $environment = getenv();
        if ($home !== null) {
            $environment['HOME'] = $home;
        }

        $connector = self::connectorUnderTest()->id();
        $built = \dirname(__DIR__, 2) . '/ext/modules/ladybug.so';
        $load = $connector === 'ext' && is_file($built) ? ['-d', "extension={$built}"] : [];
        if ($openBasedir !== null) {
            array_push($load, '-d', "open_basedir={$openBasedir}");
        }
        $log = $this->directory . '/child.log';
        file_put_contents($log, '');

        $process = proc_open(
            [
                PHP_BINARY, ...$load, '-r', $code, '--',
                \dirname(__DIR__, 2) . '/vendor/autoload.php',
                json_encode([$path, $config, $connector, $readOnly, $removeCwd, $errorHandler], JSON_THROW_ON_ERROR),
            ],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $cwd,
            $environment,
        );
        self::assertIsResource($process);

        $deadline = time() + self::TIMEOUT;
        while (($status = proc_get_status($process))['running'] && time() < $deadline) {
            usleep(10_000);
        }
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);

        $output = (string) file_get_contents($log);
        self::assertFalse($status['running'], "The open did not end: {$output}");
        self::assertSame(0, $status['exitcode'], $output);

        return $output;
    }

    private function lock(string $directory, int $mode): void
    {
        $this->locked[] = $directory;
        chmod($directory, 0o000);
        clearstatcache();
        // Not file_exists("$directory/."): a ZTS PHP removes the dot and sees the directory.
        if (is_executable($directory)) {
            self::markTestSkipped('This user can search every directory.');
        }
        chmod($directory, $mode);
    }

    private static function linkLimit(): int
    {
        return \PHP_OS_FAMILY === 'Darwin' ? 32 : 40;
    }

    private function link(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            self::markTestSkipped('This system cannot make a symbolic link.');
        }
        $this->links[] = $link;
    }

    /**
     * Relative links $prefix1 to $prefix$length: the first one points to $target and each other one
     * to the link before it.
     *
     * @return list<string> the paths of the links, so that the item n goes through n + 1 links
     */
    private function chain(string $prefix, string $target, int $length): array
    {
        $links = [];
        for ($i = 1; $i <= $length; ++$i) {
            $this->link($target, $prefix . $i);
            $links[] = $prefix . $i;
            $target = basename($prefix) . $i;
        }

        return $links;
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
