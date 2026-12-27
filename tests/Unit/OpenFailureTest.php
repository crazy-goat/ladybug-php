<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\Connector\OpenFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenFailure::class)]
final class OpenFailureTest extends TestCase
{
    /** @return iterable<string, array{string, string}> the given path, and what liblbug calls it */
    public static function paths(): iterable
    {
        yield 'relative' => ['data/graph', '/srv/app/data/graph'];
        yield 'relative with dots' => ['./a/../data//graph', '/srv/app/data/graph'];
        yield 'above the working directory' => ['../graph', '/srv/graph'];
        yield 'a trailing slash' => ['data/', '/srv/app/data/'];
        yield 'absolute' => ['/srv/./data/graph', '/srv/data/graph'];
        yield 'below HOME' => ['~/graph', '/home/someone/graph'];
        yield 'a space and a dollar sign' => ['my $1 graph', '/srv/my app/my $1 graph'];
    }

    #[DataProvider('paths')]
    public function testTheReasonShowsThePathAsGiven(string $given, string $resolved): void
    {
        self::assertStringEndsWith(
            " Reason: Cannot open file {$given}: No such file or directory",
            OpenFailure::message($given, "Cannot open file {$resolved}: No such file or directory"),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function directories(): iterable
    {
        yield 'the working directory' => ['.', '/srv/app/'];
        yield 'the parent directory' => ['..', '/srv/'];
        yield 'HOME' => ['~', '/home/someone'];
        yield 'the root' => ['/', '/'];
    }

    #[DataProvider('directories')]
    public function testADirectoryIsNamedAsGiven(string $given, string $resolved): void
    {
        self::assertStringEndsWith(
            " Reason: Database path cannot be a directory: {$given}",
            OpenFailure::message($given, "Database path cannot be a directory: {$resolved}"),
        );
    }

    public function testAUrlInTheReasonStays(): void
    {
        $url = 'See the docs: https://docs.ladybugdb.com/concurrency for more information.';

        self::assertStringEndsWith(
            " Reason: lock on file : concurrency (held)\n{$url}",
            OpenFailure::message('concurrency', "lock on file : /srv/app/concurrency (held)\n{$url}"),
        );
    }
}
