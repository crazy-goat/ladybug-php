<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs `tools/build-ext-mirror.sh --push` in a throwaway copy of the repository. `gh` is faked to
 * clone a local bare repository, and git sees no user or system configuration, so no credential
 * can reach the real mirror.
 */
#[CoversNothing]
final class BuildExtMirrorScriptTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private const FAKES = [
        // gh repo clone <repo> <dir> -- --quiet
        'gh' => "#!/bin/sh\nexec git clone --quiet \"\$FAKE_MIRROR\" \"\$4\"\n",
        // BSD mktemp ignores TMPDIR without a template.
        'mktemp' => "#!/bin/sh\nexec /usr/bin/mktemp -d \"\$TMPDIR/mirror.XXXXXX\"\n",
    ];

    private string $directory;

    private string $source;

    /** @var array<string, string> */
    private array $environment;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ladybug-mirror-' . bin2hex(random_bytes(6));
        $this->source = $this->directory . '/source';
        foreach (['bin', 'scratch', 'source/tools', 'source/ext/tests'] as $path) {
            self::assertTrue(mkdir($this->directory . '/' . $path, 0o777, true));
        }

        foreach (self::FAKES as $name => $body) {
            file_put_contents($this->directory . '/bin/' . $name, $body);
            chmod($this->directory . '/bin/' . $name, 0o755);
        }

        $this->environment = [
            'PATH' => $this->directory . '/bin' . PATH_SEPARATOR . getenv('PATH'),
            'HOME' => $this->directory,
            'TMPDIR' => $this->directory . '/scratch',
            'FAKE_MIRROR' => $this->directory . '/mirror.git',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Test',
            'GIT_AUTHOR_EMAIL' => 'test@example.invalid',
            'GIT_COMMITTER_NAME' => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.invalid',
        ];

        $files = ['.gitignore', 'LICENSE', 'tools/build-ext-mirror.sh', 'ext/.gitignore', 'ext/config.m4',
            'ext/composer.json', 'ext/ladybug.c', 'ext/ladybug_value.c', 'ext/php_ladybug.h',
            'ext/ladybug_arginfo.h', 'ext/ladybug.map', 'ext/tests/001-load.phpt'];
        foreach ($files as $file) {
            self::assertTrue(copy(self::ROOT . '/' . $file, $this->source . '/' . $file));
        }

        $this->succeed(['git', 'init', '--quiet', '--bare', $this->directory . '/mirror.git']);
        $this->succeed(['git', 'init', '--quiet']);
        $this->succeed(['git', 'add', '-A']);
        $this->succeed(['git', 'commit', '--quiet', '-m', 'source']);
        // Annotated, as releases are tagged: the tag object is not the commit itself.
        $this->succeed(['git', 'tag', '-a', $this->releaseTag(), '-m', 'release']);
    }

    protected function tearDown(): void
    {
        $this->succeed(['rm', '-rf', $this->directory], \dirname($this->directory));
    }

    /** @return iterable<string, array{string}> */
    public static function uncommittedFiles(): iterable
    {
        yield 'untracked test' => ['ext/tests/999-new.phpt'];
        yield 'untracked source' => ['ext/split_out.c'];
        yield 'modified source' => ['ext/ladybug.c'];
    }

    #[DataProvider('uncommittedFiles')]
    public function testPublishingRefusesAnUncommittedFile(string $file): void
    {
        file_put_contents($this->source . '/' . $file, "\n", FILE_APPEND);
        // A user setting that hides untracked files from `git status` must not hide them here.
        $this->succeed(['git', 'config', 'status.showUntrackedFiles', 'no']);

        [$exitCode, $output] = $this->publish();

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('the working tree is dirty', $output);
        self::assertStringContainsString($file, $output);
        self::assertSame('', $this->succeed(['git', 'ls-remote', $this->directory . '/mirror.git']));
    }

    public function testPublishingACleanTreeLeavesOutIgnoredTestArtefacts(): void
    {
        // What a failed `make ext-test` leaves behind: ignored by git, so the tree stays clean.
        file_put_contents($this->source . '/ext/tests/001-load.out', 'output');
        file_put_contents($this->source . '/ext/tests/001-load.php', '<?php');

        [$exitCode, $output] = $this->publish();

        self::assertSame(0, $exitCode, $output);
        $published = $this->succeed(
            ['git', '--git-dir', $this->directory . '/mirror.git', 'ls-tree', '-r', '--name-only', 'main', 'tests'],
        );
        self::assertSame("tests/001-load.phpt\n", $published);
    }

    public function testPublishingRefusesACommitAfterTheTag(): void
    {
        $this->succeed(['git', 'commit', '--quiet', '--allow-empty', '-m', 'after the release']);

        $this->assertRefused(
            $this->publish(),
            'HEAD is not the commit of tag ' . $this->releaseTag(),
        );
    }

    public function testPublishingRefusesAMissingTag(): void
    {
        $this->succeed(['git', 'tag', '-d', $this->releaseTag()]);
        // A branch of the same name is not the release tag.
        $this->succeed(['git', 'branch', $this->releaseTag()]);

        $this->assertRefused($this->publish(), 'there is no tag ' . $this->releaseTag());
    }

    public function testPublishingRefusesATagThatIsNotTheHeaderVersion(): void
    {
        $this->succeed(['git', 'tag', 'v999.0.0']);

        $this->assertRefused($this->publish('v999.0.0'), 'does not match PHP_LADYBUG_VERSION');
    }

    /** @param array{int, string} $result */
    private function assertRefused(array $result, string $message): void
    {
        [$exitCode, $output] = $result;

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString($message, $output);
        self::assertSame('', $this->succeed(['git', 'ls-remote', $this->directory . '/mirror.git']));
    }

    private function releaseTag(): string
    {
        $header = (string) file_get_contents($this->source . '/ext/php_ladybug.h');
        preg_match('/#define PHP_LADYBUG_VERSION "([^"]+)"/', $header, $match);
        self::assertTrue(isset($match[1]));

        return 'v' . $match[1];
    }

    /** @return array{int, string} */
    private function publish(?string $tag = null): array
    {
        return $this->execute(
            ['bash', 'tools/build-ext-mirror.sh', '--push', $tag ?? $this->releaseTag()],
            $this->source,
        );
    }

    /** @param list<string> $command */
    private function succeed(array $command, ?string $directory = null): string
    {
        [$exitCode, $output] = $this->execute($command, $directory ?? $this->source);
        self::assertSame(0, $exitCode, $output);

        return $output;
    }

    /**
     * @param list<string> $command
     * @return array{int, string} exit code and combined stdout and stderr
     */
    private function execute(array $command, string $directory): array
    {
        $pipes = [];
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $directory,
            $this->environment,
        );
        self::assertIsResource($process);
        // The script writes far less than a pipe buffer, so reading one after the other is safe.
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
