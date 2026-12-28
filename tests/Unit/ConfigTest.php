<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\Config;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\LadybugException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Config::class)]
final class ConfigTest extends TestCase
{
    public function testWithReplacesOnlyTheNamedFields(): void
    {
        $config = new Config(bufferPoolSize: 1024, connector: 'ffi');

        $narrowed = $config->with(readOnly: true);

        self::assertTrue($narrowed->readOnly);
        self::assertSame(1024, $narrowed->bufferPoolSize);
        self::assertSame('ffi', $narrowed->connector);
        // readonly class: the original must be untouched.
        self::assertNull($config->readOnly);
    }

    public function testWithCanSetAFieldBackToNull(): void
    {
        // The naive implementation of with() is a null-coalesce per field, which cannot
        // express "unset this again" — worth pinning, since every field defaults to null.
        $config = (new Config(maxThreads: 4))->with(maxThreads: null);

        self::assertNull($config->maxThreads);
    }

    public function testAnUnknownFieldNameIsRejectedAsALibraryException(): void
    {
        // Left to `new self(...)` this is an "Unknown named parameter" \Error, which no catch
        // block written against this library would ever catch. Note that PHPStan reports nothing
        // here — a `mixed ...$overrides` signature is opaque to it, which is why the check is
        // written by hand rather than left to static analysis.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Config has no field "bufferPollSize"');

        (new Config())->with(bufferPollSize: 1024);
    }

    public function testTheRejectionNamesTheFieldsThatDoExist(): void
    {
        try {
            (new Config())->with(threads: 4);
            self::fail('an unknown field should not be accepted');
        } catch (InvalidArgumentException $e) {
            self::assertInstanceOf(LadybugException::class, $e);
            self::assertStringContainsString('maxThreads', $e->getMessage());
        }
    }

    public function testAPositionalArgumentIsRejectedRatherThanSilentlyBound(): void
    {
        // with(1024) spreads to key 0, which PHP then binds positionally to the first
        // constructor parameter *and* by name from the defaults — a confusing \Error about
        // overwriting an argument. It is the same mistake as a typo and gets the same message.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('named arguments only');

        (new Config())->with(1024);
    }

    #[TestWith(['bufferPoolSize'])]
    #[TestWith(['maxThreads'])]
    #[TestWith(['maxDbSize'])]
    #[TestWith(['checkpointThreshold'])]
    public function testANegativeValueForAnUnsignedFieldIsRejected(string $field): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Config field \"{$field}\" cannot be negative, got -1.");

        (new Config())->with(...[$field => -1]);
    }

    public function testZeroIsAcceptedForEveryUnsignedField(): void
    {
        $config = new Config(bufferPoolSize: 0, maxThreads: 0, maxDbSize: 0, checkpointThreshold: 0);

        self::assertSame(0, $config->maxThreads);
    }

    #[TestWith(['bufferPoolSize', 8_796_093_022_208])]
    #[TestWith(['maxThreads', 4096])]
    public function testAValueAboveItsLimitIsRejected(string $field, int $limit): void
    {
        self::assertSame($limit, (new Config())->with(...[$field => $limit])->{$field});

        foreach ([$limit + 1, \PHP_INT_MAX] as $value) {
            try {
                (new Config())->with(...[$field => $value]);
                self::fail("{$value} should not be accepted");
            } catch (InvalidArgumentException $e) {
                self::assertSame("Config field \"{$field}\" cannot be above {$limit}, got {$value}.", $e->getMessage());
            }
        }
    }

    #[TestWith(['readOnly', 'yes'])]
    #[TestWith(['maxThreads', '4'])]
    public function testWithRejectsAValueOfTheWrongType(string $field, string $value): void
    {
        try {
            (new Config())->with(...[$field => $value]);
            self::fail("A string should not be accepted for {$field}");
        } catch (InvalidArgumentException $e) {
            self::assertStringStartsWith('Config::with(): ', $e->getMessage());
            self::assertStringContainsString('$' . $field, $e->getMessage());
            self::assertInstanceOf(\TypeError::class, $e->getPrevious());
        }
    }

    public function testEnableMultiWritesDefaultsToNullAndKeepsFalse(): void
    {
        self::assertNull((new Config())->enableMultiWrites);
        self::assertFalse((new Config())->with(enableMultiWrites: false)->enableMultiWrites);
        self::assertFalse((new Config(enableMultiWrites: false))->with(readOnly: true)->enableMultiWrites);
    }

    public function testReadOnlyIsAShorthandForTheConstructor(): void
    {
        self::assertTrue(Config::readOnly()->readOnly);
    }
}
