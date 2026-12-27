<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit\Ffi;

use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\LibraryLoader;
use Ladybug\Connector\Ffi\LibraryLocator;
use Ladybug\Exception\ConnectorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LibraryLoader::class)]
final class LibraryLoaderTest extends TestCase
{
    /** Two copies segfault on Linux (#189). The refusal comes before the load, so this process survives. */
    public function testASecondLiblbugFileIsRefusedOnLinux(): void
    {
        $library = LibraryLocator::find();
        if (PHP_OS_FAMILY !== 'Linux' || $library === null || !str_contains($library, '/') || !FfiConnector::ffiIsUsable()) {
            self::markTestSkipped('needs Linux, ext-ffi and a liblbug file');
        }

        new FfiConnector($library);

        $copy = tempnam(sys_get_temp_dir(), 'liblbug');
        if ($copy === false) {
            self::fail('could not create a temporary file');
        }

        try {
            copy($library, $copy);

            // The file that is already loaded stays allowed.
            self::assertNull(LibraryLoader::refusal($library));

            $this->expectException(ConnectorException::class);
            $this->expectExceptionMessageMatches('/Refusing to load liblbug from/');

            new FfiConnector($copy);
        } finally {
            unlink($copy);
        }
    }
}
