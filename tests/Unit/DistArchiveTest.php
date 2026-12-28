<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * What `composer require` downloads: `git archive` with the export-ignore rules of
 * `.gitattributes`. A new file outside src/ has to be added here or to .gitattributes.
 */
#[CoversNothing]
final class DistArchiveTest extends TestCase
{
    private const SHIPPED = [
        'CHANGELOG.md',
        'LICENSE',
        'Makefile',
        'README.md',
        'composer.json',
        'ext/composer.json',
        'ext/config.m4',
        'ext/ladybug.c',
        'ext/ladybug.map',
        'ext/ladybug_arginfo.h',
        'ext/ladybug_value.c',
        'ext/php_ladybug.h',
        'tools/fetch-liblbug.sh',
    ];

    public function testTheArchiveContainsOnlyWhatAUserNeeds(): void
    {
        $root = \dirname(__DIR__, 2);
        if (!file_exists($root . '/.git')) {
            self::markTestSkipped('not a git checkout');
        }

        // The committed files with the attributes of the working tree.
        exec('git -C ' . escapeshellarg($root) . ' archive --worktree-attributes --format=tar HEAD | tar -tf -', $entries, $status);
        self::assertSame(0, $status);

        $files = array_values(array_filter(
            $entries,
            static fn(string $entry): bool => !str_ends_with($entry, '/')
                && preg_match('~^src/.+\.php$~', $entry) !== 1,
        ));
        sort($files, SORT_STRING);
        $shipped = self::SHIPPED;
        sort($shipped, SORT_STRING);

        self::assertSame($shipped, $files);
        self::assertContains('src/Database.php', $entries);
    }
}
