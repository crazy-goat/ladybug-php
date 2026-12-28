<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;
use PHPUnit\Framework\Attributes\DataProvider;

final class IntervalParameterTest extends IntegrationTestCase
{
    /** @return iterable<string, array{string}> */
    public static function readValues(): iterable
    {
        yield 'positive' => ['interval("1 year 2 months 3 days 4 hours 5 minutes 6 seconds 7 microseconds")'];
        yield 'zero' => ['interval("0 seconds")'];
        yield 'negative days' => ['to_days(-3)'];
        yield 'negative months' => ['to_months(-14)'];
        yield 'negative time with a fraction' => ['to_microseconds(-90061500000)'];
        yield 'mixed signs' => ['to_months(14) + to_days(-3) + to_microseconds(-1)'];
        yield '249 us' => ['to_microseconds(249)'];
        yield '-249 us' => ['to_microseconds(-249)'];
    }

    #[DataProvider('readValues')]
    public function testAReadValueWritesBackUnchanged(string $expression): void
    {
        $read = $this->connection->query("RETURN {$expression} AS v")->fetchOne();

        self::assertInterval($read, $this->roundTrip($read));
    }

    public function testAnInvertedDiffIsBoundAsNegative(): void
    {
        $diff = (new \DateTimeImmutable('2026-01-03 01:00:00.5 UTC'))->diff(new \DateTimeImmutable('2026-01-01 UTC'));
        self::assertSame(1, $diff->invert);

        $expected = $this->connection->query('RETURN to_days(-2) + to_microseconds(-3600500000) AS v')->fetchOne();

        self::assertInterval($expected, $this->roundTrip($diff));
    }

    /** @return iterable<string, array{\DateInterval, string}> */
    public static function builtInPhp(): iterable
    {
        yield 'weeks and days' => [new \DateInterval('P1W2D'), 'to_days(9)'];

        // PHP keeps whole microseconds: 0.9999999 s is 999999 us, 1.5 s is 1500000 us.
        foreach (['0.9999999' => 999999, '1.5' => 1500000, '-0.5' => -500000] as $fraction => $micros) {
            $interval = new \DateInterval('PT0S');
            $interval->f = (float) $fraction;
            yield "f = {$fraction}" => [$interval, "to_microseconds({$micros})"];
        }

        $changed = new \DateInterval('P1D');
        $changed->y = -1;
        $changed->h = 30;
        yield 'changed fields' => [$changed, 'to_months(-12) + to_days(1) + to_microseconds(108000000000)'];

        yield 'subclass with own properties' => [new class ('P2Y') extends \DateInterval {
            public int $extra = 5;
            public bool $from_string = true;
        }, 'to_months(24)'];

        yield 'subclass that is Stringable' => [new class ('P1D') extends \DateInterval implements \Stringable {
            public function __toString(): string
            {
                return 'text';
            }

            /** @return array<mixed> */
            public function __serialize(): array
            {
                return [];
            }
        }, 'to_days(1)'];
    }

    #[DataProvider('builtInPhp')]
    public function testAnIntervalBuiltInPhpIsBound(\DateInterval $interval, string $expression): void
    {
        $expected = $this->connection->query("RETURN {$expression} AS v")->fetchOne();

        self::assertInterval($expected, $this->roundTrip($interval));
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function limits(): iterable
    {
        yield 'largest' => [['m' => 2147483647, 'd' => 2147483647, 's' => 9223372036854]];
        yield 'smallest' => [['m' => -2147483648, 'd' => -2147483648, 's' => -9223372036854]];
    }

    /** @param array<string, int> $fields */
    #[DataProvider('limits')]
    public function testTheLimitsAreBound(array $fields): void
    {
        $value = self::interval($fields);

        $actual = $this->roundTrip($value);

        self::assertSame($fields['m'], $actual->y * 12 + $actual->m);
        self::assertSame($fields['d'], $actual->d);
        self::assertSame($fields['s'], $actual->h * 3600 + $actual->i * 60 + $actual->s);
    }

    /** @return iterable<string, array{\DateInterval, string}> */
    public static function refused(): iterable
    {
        $text = \DateInterval::createFromDateString('1 day');
        \assert($text !== false);
        yield 'from a date string' => [$text, 'createFromDateString()'];

        $unconstructed = (new \ReflectionClass(new class ('P1D') extends \DateInterval {}))->newInstanceWithoutConstructor();
        yield 'not constructed' => [$unconstructed, 'not initialised'];

        foreach ([
            'months' => ['m' => 2147483648],
            'years' => ['y' => \PHP_INT_MAX],
            'negative months' => ['m' => -2147483649],
            'days' => ['d' => 2147483648],
            'seconds' => ['s' => 9223372036855],
            'hours' => ['h' => \PHP_INT_MAX],
            'negation' => ['d' => \PHP_INT_MIN, 'invert' => 1],
        ] as $name => $fields) {
            yield "out of range: {$name}" => [self::interval($fields), 'out of the range'];
        }
    }

    #[DataProvider('refused')]
    public function testAnIntervalThatCannotBeBoundIsRefused(\DateInterval $interval, string $reason): void
    {
        $this->connection->transaction(function () use ($interval, $reason): void {
            try {
                $this->connection->query('RETURN $v AS v', ['v' => $interval]);
                self::fail('The interval was bound.');
            } catch (TypeException $e) {
                self::assertStringStartsWith('Cannot bind $v: ', $e->getMessage());
                self::assertStringContainsString($reason, $e->getMessage());
            }

            // Nothing ran, so the transaction goes on.
            self::assertSame(1, $this->connection->query('RETURN 1')->fetchOne());
        });
    }

    public function testAnIntervalIsWrittenInATransaction(): void
    {
        $this->connection->run('CREATE NODE TABLE Task(id INT64, took INTERVAL, PRIMARY KEY(id))');
        $value = self::interval(['d' => 2, 's' => 3, 'invert' => 1]);

        $this->connection->transaction(function () use ($value): void {
            $this->connection->run('CREATE (:Task {id: 1, took: $v})', ['v' => $value]);
        });

        self::assertInterval(
            $this->connection->query('RETURN to_days(-2) + to_microseconds(-3000000) AS v')->fetchOne(),
            $this->connection->query('MATCH (t:Task) RETURN t.took')->fetchOne(),
        );
    }

    public function testTheCallerKeepsTheSameObject(): void
    {
        $value = new \DateInterval('P1D');
        $reference = $value;
        $before = serialize($value);

        $result = $this->connection->query('RETURN $v AS v', ['v' => &$reference]);

        self::assertSame($value, $result->parameters['v']);
        self::assertSame($value, $reference);
        self::assertSame($before, serialize($value));

        try {
            $this->connection->query('RETURN CAST($v AS INT64)', ['v' => &$reference]);
            self::fail('The query ran.');
        } catch (QueryException $e) {
            self::assertSame($value, $e->parameters['v']);
        }
    }

    /** @return iterable<string, array{\DateInterval}> */
    public static function copiedIntervals(): iterable
    {
        yield 'plain' => [new \DateInterval('P1D')];

        yield 'subclass that is Stringable' => [new class ('P1D') extends \DateInterval implements \Stringable {
            public function __toString(): string
            {
                return '1 day';
            }
        }];
    }

    #[DataProvider('copiedIntervals')]
    public function testCopyIntoRefusesAnInterval(\DateInterval $interval): void
    {
        $this->connection->run('CREATE NODE TABLE Task(id INT64, took INTERVAL, PRIMARY KEY(id))');

        $this->expectException(TypeException::class);
        $this->expectExceptionMessage('use CREATE with a parameter');
        $this->connection->copyInto('Task', [[1, $interval]]);
    }

    /** @param array<string, int> $fields */
    private static function interval(array $fields): \DateInterval
    {
        $interval = new \DateInterval('PT0S');
        foreach ($fields as $name => $field) {
            $interval->{$name} = $field;
        }

        return $interval;
    }

    private function roundTrip(mixed $value): \DateInterval
    {
        $result = $this->connection->query('RETURN $v AS v', ['v' => $value])->fetchOne();
        self::assertInstanceOf(\DateInterval::class, $result);

        return $result;
    }

    private static function assertInterval(mixed $expected, mixed $actual): void
    {
        self::assertInstanceOf(\DateInterval::class, $expected);
        self::assertInstanceOf(\DateInterval::class, $actual);
        self::assertSame(serialize($expected), serialize($actual));
    }
}
