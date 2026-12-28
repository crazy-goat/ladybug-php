<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Database;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Where a database path leads after chdir(). Only a thread safe (ZTS) PHP has a working directory
 * that differs from the directory of the process, so only there these tests can tell the two apart.
 */
final class RelativePathTest extends IntegrationTestCase
{
    private string $previousDirectory;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDirectory = (string) getcwd();
        $this->directory = \dirname($this->databasePath());
        mkdir($this->directory . '/sub');
        chdir($this->directory . '/sub');
    }

    protected function tearDown(): void
    {
        chdir($this->previousDirectory);

        parent::tearDown();
    }

    #[TestWith(['relative.lbdb', 'sub/relative.lbdb'])]
    #[TestWith(['./dot.lbdb', 'sub/dot.lbdb'])]
    #[TestWith(['../parent.lbdb', 'parent.lbdb'])]
    #[TestWith(['missing/../normalised.lbdb', 'sub/normalised.lbdb'])]
    public function testARelativePathStartsAtTheWorkingDirectory(string $path, string $file): void
    {
        $database = new Database($path, connector: self::connectorUnderTest());
        $database->close();

        self::assertSame($path, $database->path);
        self::assertFileExists($this->directory . '/' . $file);
    }

    public function testATildeStillMeansTheHomeDirectory(): void
    {
        $home = getenv('HOME');
        putenv('HOME=' . $this->directory);

        try {
            (new Database('~/home.lbdb', connector: self::connectorUnderTest()))->close();
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
        }

        self::assertFileExists($this->directory . '/home.lbdb');
    }

    #[TestWith([''])]
    #[TestWith([':memory:'])]
    public function testAnInMemoryPathMakesNoFile(string $path): void
    {
        $database = new Database($path, connector: self::connectorUnderTest());
        $database->connect()->run('CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
        $database->close();

        self::assertSame(['.', '..'], scandir($this->directory . '/sub'));
    }
}
