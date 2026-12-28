<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\PathLimit;
use PHPUnit\Framework\TestCase;

/** The message check alone: a translated message needs a locale that not every system has. */
final class PathLimitTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ladybug-denied-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        chmod($this->directory, 0o700);
        rmdir($this->directory);
    }

    public function testTheEnglishAndTheTranslatedTextMeanDenied(): void
    {
        self::assertTrue($this->isDenied('readlink(): Permission denied', null));
        self::assertTrue($this->isDenied('readlink(): Brak dostępu', 'Brak dostępu'));
        self::assertFalse($this->isDenied('readlink(): Niepoprawny argument', 'Brak dostępu'));
    }

    public function testWithoutATranslationTheDirectoryAnswers(): void
    {
        // A searchable directory, whatever the message says.
        self::assertFalse($this->isDenied('readlink(): Brak dostępu', null));

        chmod($this->directory, 0o600);
        clearstatcache();
        if (is_executable($this->directory)) {
            self::markTestSkipped('This user can search every directory.');
        }

        self::assertTrue($this->isDenied('readlink(): Brak dostępu', null));
        // An English text that is not EACCES is not a translation.
        self::assertFalse($this->isDenied('readlink(): Invalid argument', null));
    }

    private function isDenied(string $warning, ?string $translated): bool
    {
        $method = new \ReflectionMethod(PathLimit::class, 'isDenied');

        return $method->invoke(null, $warning, $this->directory, $translated);
    }
}
