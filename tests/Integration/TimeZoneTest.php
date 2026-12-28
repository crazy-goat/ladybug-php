<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;

/** liblbug ignores an offset in a timestamp text, so dates are converted to UTC. */
final class TimeZoneTest extends IntegrationTestCase
{
    private const FORMAT = 'Y-m-d H:i:s.u P';

    /** @return iterable<string, array{\DateTimeInterface, string}> */
    public static function dates(): iterable
    {
        $warsaw = new \DateTimeZone('Europe/Warsaw');

        yield 'offset' => [new \DateTime('2024-05-06 03:00:00.123456+05:00'), '2024-05-05 22:00:00.123456'];
        yield 'negative offset' => [new \DateTimeImmutable('2024-12-31 23:00:00-03:30'), '2025-01-01 02:30:00.000000'];
        yield 'named zone' => [new \DateTimeImmutable('2024-05-06 00:00:00', $warsaw), '2024-05-05 22:00:00.000000'];
        yield 'before 1970' => [new \DateTime('1969-12-31 23:59:59.999999-01:00'), '1970-01-01 00:59:59.999999'];
        yield 'DST gap' => [new \DateTime('2024-03-31 02:30:00', $warsaw), '2024-03-31 01:30:00.000000'];
        yield 'DST overlap, first' => [
            (new \DateTime('2024-10-27 00:30:00+00:00'))->setTimezone($warsaw),
            '2024-10-27 00:30:00.000000',
        ];
        yield 'DST overlap, second' => [
            (new \DateTimeImmutable('2024-10-27 01:30:00+00:00'))->setTimezone($warsaw),
            '2024-10-27 01:30:00.000000',
        ];
        yield 'after year 9999' => [new \DateTime('9999-12-31 23:00:00-05:00'), '10000-01-01 04:00:00.000000'];
        yield 'UTC' => [new \DateTime('2024-05-06 07:08:09.5+00:00'), '2024-05-06 07:08:09.500000'];
    }

    #[DataProvider('dates')]
    public function testAParameterAndACopyStoreTheSameInstant(\DateTimeInterface $value, string $utc): void
    {
        $this->connection->run(
            'CREATE NODE TABLE T(id STRING, ts TIMESTAMP, tz TIMESTAMP_TZ, ms TIMESTAMP_MS, s TIMESTAMP_SEC,
             txt STRING, PRIMARY KEY(id))',
        );
        $before = $value->format(self::FORMAT . ' e');

        $this->connection->run(
            "CREATE (:T {id: 'parameter', ts: \$v, tz: \$v, ms: \$v, s: \$v, txt: \$v})",
            ['v' => $value],
        );
        $this->connection->copyInto('T', [['copy', $value, $value, $value, $value, $value]]);

        $rows = $this->connection->query('MATCH (t:T) RETURN t.ts, t.tz, t.ms, t.s, t.txt ORDER BY t.id')
            ->fetchAllNumeric();

        self::assertSame($rows[0][4], $rows[1][4]);
        self::assertSame($utc, $rows[0][4]);
        $micro = substr($utc, -7);
        foreach ($rows as $row) {
            self::assertSame(
                [
                    $utc . ' +00:00',
                    $utc . ' +00:00',
                    substr($utc, 0, -3) . '000 +00:00',
                    str_replace($micro, '.000000', $utc) . ' +00:00',
                ],
                array_map(static function (mixed $stored): string {
                    self::assertInstanceOf(\DateTimeImmutable::class, $stored);

                    return $stored->format(self::FORMAT);
                }, \array_slice($row, 0, 4)),
            );
        }

        self::assertSame($before, $value->format(self::FORMAT . ' e'), "the caller's object changed");
    }

    public function testWhatIsReadBackEqualsWhatWasWritten(): void
    {
        $written = new \DateTime('2024-05-06 07:08:09.123456', new \DateTimeZone('Asia/Tokyo'));

        $read = $this->connection->query('RETURN CAST($v AS TIMESTAMP)', ['v' => $written])->fetchOne();

        self::assertEquals($written, $read);
    }

    public function testTheResultAndTheExceptionKeepTheCallersDate(): void
    {
        $value = new \DateTime('2024-05-06 03:00:00+05:00');

        $result = $this->connection->query('RETURN CAST($v AS TIMESTAMP)', ['v' => $value]);
        self::assertSame($value, $result->parameters['v']);
        $result->close();

        try {
            // A timestamp text is not a date, so the execution fails.
            $this->connection->query('RETURN CAST($v AS DATE)', ['v' => $value]);
            self::fail('The query was not refused.');
        } catch (QueryException $e) {
            self::assertSame($value, $e->parameters['v']);
        }
    }

    public function testADateColumnKeepsTheDayOfTheZoneInACopy(): void
    {
        $this->connection->run('CREATE NODE TABLE Day(id INT64, d DATE, PRIMARY KEY(id))');
        $warsaw = new \DateTimeZone('Europe/Warsaw');
        $tokyoKeyed = new \DateTime('2024-05-06', new \DateTimeZone('Asia/Tokyo'));

        $this->connection->copyInto('Day', [[1, new \DateTimeImmutable('2024-05-06', $warsaw)]]);
        $this->connection->copyInto('Day', [['d' => $tokyoKeyed, 'id' => 2]]);
        $this->connection->copyInto('Day', [[3, new \DateTimeImmutable('2024-05-06 00:00:00-11:00')]], ['id', 'd']);

        foreach ($this->connection->query('MATCH (x:Day) RETURN x.d')->fetchColumn('x.d') as $day) {
            self::assertInstanceOf(\DateTimeImmutable::class, $day);
            self::assertSame('2024-05-06', $day->format('Y-m-d'));
        }
    }

    public function testADateColumnOfARelTableKeepsTheDayAndTheKeysAreConverted(): void
    {
        $this->connection->run('CREATE NODE TABLE Event(at TIMESTAMP, PRIMARY KEY(at))');
        $this->connection->run('CREATE REL TABLE Next(FROM Event TO Event, d DATE)');
        $warsaw = new \DateTimeZone('Europe/Warsaw');
        $from = new \DateTimeImmutable('2024-05-06', $warsaw);
        $to = new \DateTimeImmutable('2024-05-07 12:00:00', $warsaw);
        $this->connection->copyInto('Event', [[$from], [$to]]);

        self::assertSame(1, $this->connection->copyInto('Next', [[$from, $to, $from]]));

        $day = $this->connection->query('MATCH ()-[n:Next]->() RETURN n.d')->fetchOne();
        self::assertInstanceOf(\DateTimeImmutable::class, $day);
        self::assertSame('2024-05-06', $day->format('Y-m-d'));
    }

    public function testADateKeyKeepsTheDayOfTheZoneInACopy(): void
    {
        $this->connection->run('CREATE NODE TABLE Day(d DATE, PRIMARY KEY(d))');
        $this->connection->run("CREATE NODE TABLE `My 'Event`(at TIMESTAMP, PRIMARY KEY(at))");
        $this->connection->run("CREATE REL TABLE Has(FROM Day TO `My 'Event`, FROM `My 'Event` TO Day, FROM Day TO Day)");
        $warsaw = new \DateTimeZone('Europe/Warsaw');
        $day = new \DateTimeImmutable('2024-05-06', $warsaw);
        $at = new \DateTimeImmutable('2024-05-06', $warsaw);
        $this->connection->copyInto('Day', [[$day]]);
        $this->connection->run('CREATE (:`My \'Event` {at: $at})', ['at' => $at]);

        // The pair with a quote in its name cannot be passed, so it is loaded as the only one.
        $this->connection->run("CREATE REL TABLE Seen(FROM Day TO `My 'Event`)");
        $this->connection->run("CREATE REL TABLE Seen2(FROM `My 'Event` TO Day)");

        self::assertSame(1, $this->connection->copyInto('Seen', [[$day, $at]]));
        self::assertSame(1, $this->connection->copyInto('Seen2', [[$at, $day]]));
        self::assertSame(1, $this->connection->copyInto('Has', [[$day, $day]], from: 'day', to: 'DAY'));
        // A key as text first: the date in a later row is still seen.
        self::assertSame(2, $this->connection->copyInto('Has', [['2024-05-06', $day], [$day, $day]], from: 'Day', to: 'Day'));
    }

    public function testADateColumnStillRefusesATimeThatIsNotMidnight(): void
    {
        $this->connection->run('CREATE NODE TABLE Day(id INT64, d DATE, PRIMARY KEY(id))');

        // Midnight in UTC, but not in its own zone: converting would pass it silently.
        $value = new \DateTimeImmutable('2024-05-06 02:00:00+02:00');

        $this->expectException(QueryException::class);
        $this->connection->copyInto('Day', [[1, $value]]);
    }

    public function testNoMethodOfASubclassIsCalled(): void
    {
        $value = new class ('2024-05-06 03:00:00+05:00') extends \DateTime {
            public function format(string $format): string
            {
                throw new \LogicException('format() was called');
            }

            public function setTimezone(\DateTimeZone $timezone): \DateTime
            {
                throw new \LogicException('setTimezone() was called');
            }

            public function getOffset(): int
            {
                throw new \LogicException('getOffset() was called');
            }
        };
        $this->connection->run('CREATE NODE TABLE T(id INT64, ts TIMESTAMP, d DATE, PRIMARY KEY(id))');

        $this->connection->run('CREATE (:T {id: 1, ts: $v})', ['v' => $value]);
        $this->connection->copyInto('T', [[2, $value, null]]);
        $midnight = new class ('2024-05-06 00:00:00+05:00') extends \DateTimeImmutable {
            public function format(string $format): string
            {
                throw new \LogicException('format() was called');
            }
        };
        $this->connection->copyInto('T', [[3, null, $midnight]]);

        $rows = $this->connection->query('MATCH (t:T) RETURN t.ts, t.d ORDER BY t.id')->fetchAllNumeric();
        self::assertEquals(new \DateTimeImmutable('2024-05-05 22:00:00+00:00'), $rows[0][0]);
        self::assertEquals($rows[0][0], $rows[1][0]);
        self::assertEquals(new \DateTimeImmutable('2024-05-06 00:00:00+00:00'), $rows[2][1]);
    }
}
