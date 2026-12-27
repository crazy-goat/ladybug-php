<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Config;
use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\ValueReader;
use Ladybug\Exception\ConnectorException;
use Ladybug\Type\DataType;
use Ladybug\Type\Node;
use Ladybug\Type\Path;
use Ladybug\Type\Rel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/** Every LadybugDB type this client claims to understand, checked against the real thing. */
#[CoversClass(ValueReader::class)]
#[CoversClass(Path::class)]
final class TypeMappingTest extends IntegrationTestCase
{
    /** @return iterable<string, array{string, mixed}> */
    public static function scalarProvider(): iterable
    {
        yield 'INT64' => ['RETURN 42 AS v', 42];
        yield 'INT64 negative' => ['RETURN -42 AS v', -42];
        yield 'INT32' => ['RETURN CAST(7 AS INT32) AS v', 7];
        yield 'INT16' => ['RETURN CAST(7 AS INT16) AS v', 7];
        yield 'INT8' => ['RETURN CAST(7 AS INT8) AS v', 7];
        yield 'UINT64' => ['RETURN CAST(7 AS UINT64) AS v', 7];
        yield 'UINT32' => ['RETURN CAST(7 AS UINT32) AS v', 7];
        yield 'UINT16' => ['RETURN CAST(7 AS UINT16) AS v', 7];
        yield 'UINT8' => ['RETURN CAST(7 AS UINT8) AS v', 7];
        yield 'DOUBLE' => ['RETURN 1.5 AS v', 1.5];
        yield 'BOOL true' => ['RETURN true AS v', true];
        yield 'BOOL false' => ['RETURN false AS v', false];
        yield 'STRING' => ['RETURN "text" AS v', 'text'];
        yield 'STRING empty' => ['RETURN "" AS v', ''];
        yield 'STRING utf-8' => ['RETURN "zażółć gęślą jaźń" AS v', 'zażółć gęślą jaźń'];
        yield 'NULL' => ['RETURN null AS v', null];
        yield 'LIST' => ['RETURN [1, 2, 3] AS v', [1, 2, 3]];
        yield 'LIST empty' => ['RETURN CAST([] AS INT64[]) AS v', []];
        yield 'LIST nested' => ['RETURN [[1, 2], [3]] AS v', [[1, 2], [3]]];
        yield 'LIST of strings' => ['RETURN ["a", "b"] AS v', ['a', 'b']];
        yield 'LIST with null' => ['RETURN [1, null, 3] AS v', [1, null, 3]];
        yield 'STRUCT' => ['RETURN {a: 1, b: "two"} AS v', ['a' => 1, 'b' => 'two']];
        yield 'STRUCT nested' => ['RETURN {a: {b: 1}} AS v', ['a' => ['b' => 1]]];
        yield 'MAP' => ['RETURN map(["x", "y"], [1, 2]) AS v', ['x' => 1, 'y' => 2]];
        yield 'MAP duplicate key' => ['RETURN map(["b", "a", "b"], [1, 2, 3]) AS v', ['b' => 3, 'a' => 2]];
        yield 'MAP numeric string keys' => ['RETURN map(["5", "05", "5"], [1, 2, 3]) AS v', [5 => 3, '05' => 2]];
        yield 'MAP NULL key' => [
            'RETURN map(["a", null], [[1], [2]]) AS v',
            [['key' => 'a', 'value' => [1]], ['key' => null, 'value' => [2]]],
        ];
        yield 'MAP DOUBLE keys' => [
            'RETURN map([1.5, 1.5], ["a", "b"]) AS v',
            [['key' => 1.5, 'value' => 'a'], ['key' => 1.5, 'value' => 'b']],
        ];
        yield 'MAP nested keys' => [
            'RETURN map([map(["a"], [1])], [map([2], ["b"])]) AS v',
            [['key' => ['a' => 1], 'value' => [2 => 'b']]],
        ];
        yield 'UUID' => [
            'RETURN UUID("8b4e2f8a-1234-4c1a-9d2b-0f1e2d3c4b5a") AS v',
            '8b4e2f8a-1234-4c1a-9d2b-0f1e2d3c4b5a',
        ];
    }

    #[DataProvider('scalarProvider')]
    public function testScalarMapping(string $cypher, mixed $expected): void
    {
        self::assertSame($expected, $this->connection->query($cypher)->fetchOne());
    }

    public function testFloatIsMappedWithSinglePrecisionTolerance(): void
    {
        $value = $this->connection->query('RETURN CAST(1.5 AS FLOAT) AS v')->fetchOne();

        self::assertIsFloat($value);
        self::assertEqualsWithDelta(1.5, $value, 0.000001);
    }

    public function testDecimalIsMappedToAStringToPreserveScale(): void
    {
        $value = $this->connection->query('RETURN CAST("123.456" AS DECIMAL(10, 3)) AS v')->fetchOne();

        self::assertIsString($value, 'DECIMAL must not lose precision through a float');
        self::assertSame('123.456', $value);
    }

    public function testBlobIsMappedToABinaryString(): void
    {
        $value = $this->connection->query('RETURN BLOB("\\\\xAA\\\\xBB\\\\x00") AS v')->fetchOne();

        self::assertIsString($value);
        self::assertSame('aabb00', bin2hex($value));
    }

    public function testDateIsMappedToDateTimeImmutable(): void
    {
        $value = $this->connection->query('RETURN date("2026-08-17") AS v')->fetchOne();

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame('2026-08-17', $value->format('Y-m-d'));
        self::assertSame('UTC', $value->getTimezone()->getName());
    }

    public function testADateBeforeTheEpochIsMappedCorrectly(): void
    {
        $value = $this->connection->query('RETURN date("1900-01-31") AS v')->fetchOne();

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame('1900-01-31', $value->format('Y-m-d'));
    }

    public function testTimestampKeepsMicroseconds(): void
    {
        $value = $this->connection->query('RETURN timestamp("2026-08-17 10:20:30.123456") AS v')->fetchOne();

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame('2026-08-17 10:20:30.123456', $value->format('Y-m-d H:i:s.u'));
    }

    public function testATimestampBeforeTheEpochKeepsItsFraction(): void
    {
        $value = $this->connection->query('RETURN timestamp("1969-07-20 20:17:40.5") AS v')->fetchOne();

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame('1969-07-20 20:17:40.500000', $value->format('Y-m-d H:i:s.u'));
    }

    public function testFarDatesKeepTheirValueAndZone(): void
    {
        foreach (['0001-01-01', '1600-02-29', '9999-12-31'] as $date) {
            $value = $this->connection->query("RETURN date('{$date}') AS v")->fetchOne();

            self::assertInstanceOf(\DateTimeImmutable::class, $value);
            self::assertSame("{$date} 00:00:00.000000", $value->format('Y-m-d H:i:s.u'));
            self::assertSame('UTC', $value->getTimezone()->getName());
        }
    }

    public function testWholeSecondTimestampsKeepTheirValueAndZone(): void
    {
        foreach (['0500-03-01 12:00:00', '1969-07-20 20:17:40', '9999-12-31 23:59:59'] as $timestamp) {
            $value = $this->connection->query("RETURN timestamp('{$timestamp}') AS v")->fetchOne();

            self::assertInstanceOf(\DateTimeImmutable::class, $value);
            self::assertSame("{$timestamp}.000000", $value->format('Y-m-d H:i:s.u'));
            self::assertSame('UTC', $value->getTimezone()->getName());
        }
    }

    public function testEveryTemporalValueIsItsOwnObject(): void
    {
        [$first, $second] = $this->connection
            ->query('RETURN [date("1970-01-01"), date("1970-01-01")] AS v')
            ->fetchOne();

        self::assertNotSame($first, $second);
    }

    /** @return iterable<string, array{string, string}> */
    public static function timestampFlavourProvider(): iterable
    {
        yield 'TIMESTAMP_SEC' => ['CAST(timestamp("2026-08-17 10:20:30") AS TIMESTAMP_SEC)', '2026-08-17 10:20:30.000000'];
        yield 'TIMESTAMP_MS' => ['CAST(timestamp("2026-08-17 10:20:30.123") AS TIMESTAMP_MS)', '2026-08-17 10:20:30.123000'];
        yield 'TIMESTAMP_NS' => ['CAST(timestamp("2026-08-17 10:20:30.123456") AS TIMESTAMP_NS)', '2026-08-17 10:20:30.123456'];
        yield 'TIMESTAMP_TZ' => ['CAST(timestamp("2026-08-17 10:20:30") AS TIMESTAMP_TZ)', '2026-08-17 10:20:30.000000'];
    }

    #[DataProvider('timestampFlavourProvider')]
    public function testEveryTimestampFlavourIsMapped(string $expression, string $expected): void
    {
        $value = $this->connection->query("RETURN {$expression} AS v")->fetchOne();

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame($expected, $value->format('Y-m-d H:i:s.u'));
    }

    /**
     * Exact values, so both connectors are held to the same answer across the whole range.
     * TIMESTAMP_NS stops at 1677..2262: liblbug itself wraps around outside it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function temporalRangeProvider(): iterable
    {
        foreach (['0500-03-01', '1969-07-20', '9999-12-31', '10000-01-01', '294000-01-01'] as $day) {
            yield "DATE {$day}" => ["date('{$day}')", "{$day} 00:00:00.000000"];

            $timestamp = "timestamp('{$day} 23:59:59.999999')";
            yield "TIMESTAMP {$day}" => [$timestamp, "{$day} 23:59:59.999999"];
            yield "TIMESTAMP_TZ {$day}" => ["CAST({$timestamp} AS TIMESTAMP_TZ)", "{$day} 23:59:59.999999"];

            $whole = "timestamp('{$day} 12:34:56')";
            yield "TIMESTAMP_SEC {$day}" => ["CAST({$whole} AS TIMESTAMP_SEC)", "{$day} 12:34:56.000000"];
            yield "TIMESTAMP_MS {$day}" => [
                "CAST(timestamp('{$day} 12:34:56.789') AS TIMESTAMP_MS)",
                "{$day} 12:34:56.789000",
            ];
        }

        foreach (['1700-01-01', '1969-07-20', '2200-01-01'] as $day) {
            yield "TIMESTAMP_NS {$day}" => [
                "CAST(timestamp('{$day} 12:34:56.789012') AS TIMESTAMP_NS)",
                "{$day} 12:34:56.789012",
            ];
        }
    }

    #[DataProvider('temporalRangeProvider')]
    public function testTemporalValuesAreExactAcrossTheRange(string $expression, string $expected): void
    {
        $value = $this->connection->query("RETURN {$expression} AS v")->fetchOne();

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame($expected, $value->format('Y-m-d H:i:s.u'));
        self::assertSame('UTC', $value->getTimezone()->getName());
        self::assertSame(0, $value->getOffset());
        // The object must be usable for arithmetic, not only printable.
        self::assertSame(
            $value->getTimestamp() + 86400,
            $value->modify('+1 day')->getTimestamp(),
        );
    }

    public function testEachTemporalValueIsItsOwnObject(): void
    {
        $row = $this->connection->query('RETURN [date("2001-02-03"), date("2004-05-06")] AS v')->fetchOne();

        self::assertIsArray($row);
        self::assertContainsOnlyInstancesOf(\DateTimeImmutable::class, $row);
        self::assertSame(
            ['2001-02-03', '2004-05-06'],
            array_map(static fn(\DateTimeImmutable $date): string => $date->format('Y-m-d'), $row),
        );
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function columnsAndListsWithOneTypeForAllValues(): iterable
    {
        yield 'CASE with mixed branches' => [
            'UNWIND [0, 1, 2] AS i RETURN CASE i WHEN 0 THEN NULL WHEN 1 THEN 1 ELSE 2.5 END AS v',
            // liblbug binds the column as DOUBLE, the common type of the branches.
            [null, 1.0, 2.5],
        ];
        yield 'COALESCE' => ['UNWIND [NULL, 1, 2] AS i RETURN coalesce(i, 0.5) AS v', [0.5, 1.0, 2.0]];
        yield 'list that starts with NULL' => ['RETURN [NULL, 1, NULL, 2] AS v', [[null, 1, null, 2]]];
        yield 'list of lists' => ['RETURN [[NULL], [1], []] AS v', [[[null], [1], []]]];
        yield 'lists of different types in one value' => [
            "RETURN {a: [1, 2], b: ['x'], c: [true]} AS v",
            [['a' => [1, 2], 'b' => ['x'], 'c' => [true]]],
        ];
    }

    /** @param list<mixed> $expected */
    #[DataProvider('columnsAndListsWithOneTypeForAllValues')]
    public function testValuesKeepTheTypeOfTheirColumnOrList(string $query, array $expected): void
    {
        $result = $this->connection->query($query);

        $values = [];
        while (($row = $result->fetchRow()) !== null) {
            $values[] = $row['v'];
        }

        self::assertSame($expected, $values);
    }

    public function testIntervalIsMappedToDateInterval(): void
    {
        $value = $this->connection->query('RETURN interval("1 year 2 days 3 hours 4 minutes") AS v')->fetchOne();

        self::assertInstanceOf(\DateInterval::class, $value);
        self::assertSame(1, $value->y);
        self::assertSame(2, $value->d);
        self::assertSame(3, $value->h);
        self::assertSame(4, $value->i);
    }

    /** @return iterable<string, array{string, array<string, int|float>}> */
    public static function intervalShapes(): iterable
    {
        yield 'every unit' => [
            'interval("1 year 2 months 3 days 4 hours 5 minutes 6 seconds 7 microseconds")',
            ['y' => 1, 'm' => 2, 'd' => 3, 'h' => 4, 'i' => 5, 's' => 6, 'f' => 0.000007],
        ];
        yield 'zero' => ['interval("0 seconds")', []];
        yield 'negative days' => ['to_days(-3)', ['d' => -3]];
        yield 'negative months' => ['to_months(-14)', ['y' => -1, 'm' => -2]];
        yield 'negative time with a fraction' => ['to_microseconds(-90061500000)', ['h' => -25, 'i' => -1, 's' => -1, 'f' => -0.5]];
    }

    /** @param array<string, int|float> $fields */
    #[DataProvider('intervalShapes')]
    public function testIntervalLooksLikeOneFilledInPhp(string $expression, array $fields): void
    {
        $expected = new \DateInterval('PT0S');
        foreach ($fields as $name => $field) {
            $expected->{$name} = $field;
        }

        $value = $this->connection->query("RETURN {$expression} AS v")->fetchOne();

        self::assertInstanceOf(\DateInterval::class, $value);
        self::assertSame(serialize($expected), serialize($value));
    }

    /** @return iterable<string, array{string}> */
    public static function startsNearADstChange(): iterable
    {
        yield 'before the clocks go forward' => ['2021-03-28 00:30:00'];
        yield 'after the clocks go forward' => ['2021-03-28 02:30:00'];
        yield 'before the clocks go back' => ['2021-10-31 00:30:00'];
        yield 'after the clocks go back' => ['2021-10-31 02:30:00'];
    }

    /** serialize() does not show everything that date arithmetic reads from an interval. */
    #[DataProvider('startsNearADstChange')]
    public function testIntervalDoesDateArithmeticLikeOneFilledInPhp(string $start): void
    {
        $expected = new \DateInterval('PT0S');
        $expected->h = 2;
        $value = $this->connection->query('RETURN to_microseconds(7200000000) AS v')->fetchOne();
        self::assertInstanceOf(\DateInterval::class, $value);

        $date = new \DateTimeImmutable($start, new \DateTimeZone('Europe/London'));
        $results = static fn(\DateInterval $interval): array => array_map(
            static fn(\DateTimeInterface $result): string => $result->format('c U'),
            [$date->add($interval), $date->sub($interval), ...new \DatePeriod($date, $interval, 3)],
        );

        self::assertSame($results($expected), $results($value));
    }

    /**
     * Fractions whose nearest double, times 1e6, truncates one microsecond low (#188), and
     * ordinary ones that must keep printing as people expect.
     *
     * @return iterable<string, array{int}>
     */
    public static function intervalFractions(): iterable
    {
        foreach ([1, 249, 251, 489, 498, 524287, 500000, 999999] as $micros) {
            yield "{$micros} us" => [$micros];
            yield "-{$micros} us" => [-$micros];
        }
    }

    #[DataProvider('intervalFractions')]
    public function testIntervalKeepsEveryMicrosecond(int $micros): void
    {
        $value = $this->connection->query("RETURN to_microseconds({$micros}) AS v")->fetchOne();
        self::assertInstanceOf(\DateInterval::class, $value);

        self::assertSame((string) $micros, (string) (int) $value->format('%f'));
        self::assertSame(\sprintf('%06d', $micros), $value->format('%F'));
        self::assertSame($micros / 1_000_000, $value->f);

        $start = new \DateTimeImmutable('2001-01-01 00:00:10 UTC');
        $moved = static fn(\DateTimeImmutable $date): int => (int) $date->format('Uu') - (int) $start->format('Uu');
        self::assertSame($micros, $moved($start->add($value)));
        self::assertSame(-$micros, $moved($start->sub($value)));
    }

    public function testInt128IsMappedToANumericString(): void
    {
        $value = $this->connection->query('RETURN CAST("170141183460469231731687303715884105727" AS INT128) AS v')->fetchOne();

        self::assertSame('170141183460469231731687303715884105727', $value, 'INT128 must survive as a string');
    }

    /** @return iterable<string, array{string}> */
    public static function int128EdgeValues(): iterable
    {
        foreach ([
            'min' => '-170141183460469231731687303715884105728',
            'max' => '170141183460469231731687303715884105727',
            'zero' => '0',
            'minus one' => '-1',
            'a small negative' => '-5',
            'int64 min' => '-9223372036854775808',
            'below int64 min' => '-9223372036854775809',
            'int64 max' => '9223372036854775807',
            'above int64 max' => '9223372036854775808',
            'uint64 max' => '18446744073709551615',
            'two to the 64' => '18446744073709551616',
            'minus uint64 max' => '-18446744073709551615',
            'minus two to the 64' => '-18446744073709551616',
            'below minus two to the 64' => '-18446744073709551617',
            'zeros inside' => '-1000000000000000000000000000000000001',
        ] as $name => $value) {
            yield $name => [$value];
        }
    }

    #[DataProvider('int128EdgeValues')]
    public function testInt128EdgeValuesSurviveAtEveryDepth(string $expected): void
    {
        $cast = "CAST('{$expected}' AS INT128)";

        $row = $this->connection->query(
            "RETURN {$cast} AS v, [{$cast}] AS l, {s: {$cast}} AS s, map(['k'], [{$cast}]) AS m",
        )->fetchAll()[0];

        self::assertSame($expected, $row['v']);
        self::assertSame([$expected], $row['l']);
        self::assertSame(['s' => $expected], $row['s']);
        self::assertSame(['k' => $expected], $row['m']);
    }

    #[DataProvider('int128EdgeValues')]
    public function testInt128EdgeValuesCanBeWritten(string $expected): void
    {
        $this->connection->run('CREATE NODE TABLE Big(id INT64, v INT128, PRIMARY KEY(id))');
        $this->connection->prepare('CREATE (:Big {id: 1, v: CAST($v AS INT128)})')->execute(['v' => $expected]);
        $this->connection->copyInto('Big', [['id' => 2, 'v' => $expected]]);

        $rows = $this->connection->query('MATCH (b:Big) RETURN b.v AS v ORDER BY b.id')->fetchAll();

        self::assertSame([['v' => $expected], ['v' => $expected]], $rows);
    }

    /** bcmath cannot be unloaded from a running process, so a child PHP has its functions disabled. */
    public function testFfiReadsNegativeInt128WithoutBcmath(): void
    {
        if (!self::connectorUnderTest() instanceof FfiConnector) {
            self::markTestSkipped('The extension never calls PHP functions to read INT128.');
        }

        $code = \sprintf(
            'require %s; $c = (new Ladybug\Database(":memory:", connector: new Ladybug\Connector\Ffi\FfiConnector()))->connect();'
            . ' echo $c->query("RETURN CAST(\'-1\' AS INT128)")->fetchOne();',
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
        );
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=bcadd,bcmul', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $output . $errors);
        self::assertSame('-1', $output);
    }

    public function testNodeIsMappedToANodeObject(): void
    {
        $this->createPersonSchema();
        $this->connection->run("CREATE (:Person {name: 'Piotr', age: 40})");

        $node = $this->connection->query('MATCH (p:Person) RETURN p')->fetchOne();

        self::assertInstanceOf(Node::class, $node);
        self::assertSame('Person', $node->label);
        self::assertSame('Piotr', $node->get('name'));
        self::assertSame(40, $node->get('age'));
        self::assertNull($node->get('score'), 'unset properties are present and null');
    }

    public function testRelIsMappedToARelObject(): void
    {
        $this->createPersonSchema();
        $this->connection->run("CREATE (:Person {name: 'Piotr', age: 40})");
        $this->connection->run("CREATE (:Person {name: 'Ada', age: 36})");
        $this->connection->run(
            "MATCH (a:Person), (b:Person) WHERE a.name = 'Piotr' AND b.name = 'Ada' CREATE (a)-[:Knows {since: 2019}]->(b)",
        );

        $rel = $this->connection->query('MATCH ()-[k:Knows]->() RETURN k')->fetchOne();

        self::assertInstanceOf(Rel::class, $rel);
        self::assertSame('Knows', $rel->label);
        self::assertSame(2019, $rel->get('since'));
        self::assertFalse($rel->src->equals($rel->dst));
    }

    public function testAPatternCanBeTraversed(): void
    {
        $this->createPersonSchema();
        $this->connection->run("CREATE (:Person {name: 'Piotr', age: 40})");
        $this->connection->run("CREATE (:Person {name: 'Ada', age: 36})");
        $this->connection->run(
            "MATCH (a:Person), (b:Person) WHERE a.name = 'Piotr' AND b.name = 'Ada' CREATE (a)-[:Knows {since: 2019}]->(b)",
        );

        $row = $this->connection
            ->query('MATCH (a:Person)-[k:Knows]->(b:Person) RETURN a.name, b.name, k.since')
            ->fetchRow();

        self::assertSame(['a.name' => 'Piotr', 'b.name' => 'Ada', 'k.since' => 2019], $row);
    }

    public function testARecursivePathArrivesAsAPathObject(): void
    {
        $path = $this->threeNodeChain();

        self::assertInstanceOf(Path::class, $path);
        self::assertSame(2, $path->length());
        self::assertCount(3, $path->nodes);
        self::assertCount(2, $path->rels);
    }

    public function testAPathCarriesFullyConvertedNodesAndRels(): void
    {
        // The members must be the same Node and Rel instances every other query produces —
        // a path is not a special case with its own reduced representation.
        $path = $this->threeNodeChain();

        $names = [];
        foreach ($path->nodes as $node) {
            self::assertInstanceOf(Node::class, $node);
            $names[] = $node->get('name');
        }

        $years = [];
        foreach ($path->rels as $rel) {
            self::assertInstanceOf(Rel::class, $rel);
            $years[] = $rel->get('since');
        }

        self::assertSame(['a', 'b', 'c'], $names);
        self::assertSame([2001, 2002], $years);
    }

    public function testAPathKnowsItsEndpoints(): void
    {
        $path = $this->threeNodeChain();

        self::assertSame('a', $path->start()?->get('name'));
        self::assertSame('c', $path->end()?->get('name'));
        // Endpoints follow traversal order, and the rels connect them in that order.
        self::assertEquals($path->nodes[0]->id, $path->rels[0]->src);
        self::assertEquals($path->nodes[2]->id, $path->rels[1]->dst);
    }

    public function testAPathIsJsonSerialisable(): void
    {
        $json = json_decode(json_encode($this->threeNodeChain(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($json);
        self::assertArrayHasKey('_nodes', $json);
        self::assertArrayHasKey('_rels', $json);
        self::assertCount(3, $json['_nodes']);
        self::assertSame('a', $json['_nodes'][0]['name']);
    }

    /** a -[since 2001]-> b -[since 2002]-> c, returned as a path. */
    private function threeNodeChain(): mixed
    {
        $this->connection->run('CREATE NODE TABLE Chain(name STRING, PRIMARY KEY(name))');
        $this->connection->run('CREATE REL TABLE Step(FROM Chain TO Chain, since INT64)');
        foreach (['a', 'b', 'c'] as $name) {
            $this->connection->run('CREATE (:Chain {name: $name})', ['name' => $name]);
        }

        $this->connection->run("MATCH (x:Chain {name: 'a'}), (y:Chain {name: 'b'}) CREATE (x)-[:Step {since: 2001}]->(y)");
        $this->connection->run("MATCH (x:Chain {name: 'b'}), (y:Chain {name: 'c'}) CREATE (x)-[:Step {since: 2002}]->(y)");

        return $this->connection
            ->query("MATCH p = (x:Chain {name: 'a'})-[:Step*1..3]->(y:Chain {name: 'c'}) RETURN p")
            ->fetchOne();
    }

    public function testAFixedSizeArrayArrivesAsLiblbugsOwnRendering(): void
    {
        // liblbug 0.24.1's list accessors reject ARRAY: lbug_value_get_list_size() fails on a
        // fixed-size array rather than returning its length. The value itself is intact, so
        // both connectors fall back to liblbug's rendering instead of throwing — before this
        // was handled, FFI silently returned [] and the extension corrupted the Zend heap.
        $value = $this->connection->query('RETURN cast([1, 2, 3] AS INT64[3]) AS a')->fetchOne();

        self::assertSame('[1,2,3]', $value);
    }

    public function testAnArrayColumnRoundTrips(): void
    {
        $this->connection->run('CREATE NODE TABLE Vec(id INT64, v INT64[3], PRIMARY KEY(id))');
        $this->connection->run('CREATE (:Vec {id: 1, v: cast([4, 5, 6] AS INT64[3])})');

        self::assertSame('[4,5,6]', $this->connection->query('MATCH (v:Vec) RETURN v.v')->fetchOne());
    }

    public function testCastingAnArrayToAListGivesStructure(): void
    {
        // The documented way to get a PHP array out of an ARRAY column: ask Cypher for a LIST,
        // which liblbug's accessors do support.
        $value = $this->connection->query('RETURN cast(cast([1, 2, 3] AS INT64[3]) AS INT64[]) AS l')->fetchOne();

        self::assertSame([1, 2, 3], $value);
    }

    public function testAUnionArrivesAsLiblbugsOwnRendering(): void
    {
        // Same limitation on the struct side: lbug_value_get_struct_field_value() fails for
        // the second field of a UNION. Reading it unchecked segfaulted on a garbage handle.
        $this->connection->run('CREATE NODE TABLE U(id INT64, v UNION(a INT64, b STRING), PRIMARY KEY(id))');
        $this->connection->run('CREATE (:U {id: 1, v: 42})');

        self::assertSame('42', $this->connection->query('MATCH (u:U) RETURN u.v')->fetchOne());
    }

    public function testEveryRowOfAColumnIsMappedByItsOwnValue(): void
    {
        // The FFI connector reads the column types once per result, so rows that start with
        // NULL, change UNION member or follow a NULL list element must still come out right.
        $this->connection->run('CREATE NODE TABLE R(id SERIAL, n INT64, u UNION(a INT64, b STRING), l INT64[], PRIMARY KEY(id))');
        $this->connection->run('CREATE (:R)');
        $this->connection->run('CREATE (:R {n: 1, u: union_value(a := 2), l: [null, 3]})');
        $this->connection->run('CREATE (:R {n: 4, u: union_value(b := "five"), l: [6]})');

        $rows = $this->connection->query('MATCH (r:R) RETURN r.id, r.n, r.u, r.l ORDER BY r.id')->fetchAllNumeric();

        self::assertSame([
            [0, null, null, null],
            [1, 1, '2', [null, 3]],
            [2, 4, 'five', [6]],
        ], $rows);
    }

    public function testEachResultOfAChainHasItsOwnColumnTypes(): void
    {
        $first = $this->connection->query('RETURN 1 AS v; RETURN "two" AS v');
        self::assertSame(1, $first->fetchOne());

        $second = $first->nextResultSet();
        self::assertNotNull($second);
        self::assertSame('two', $second->fetchOne());
    }

    public function testColumnTypesAreReported(): void
    {
        $result = $this->connection->query('RETURN 1 AS i, 1.5 AS f, "s" AS s, true AS b, date("2026-01-01") AS d');

        self::assertSame(
            [DataType::Int64, DataType::Double, DataType::String, DataType::Bool, DataType::Date],
            $result->columnTypes(),
        );
    }

    public function testFfiNamesTheCTypeWhenAScalarGetterFails(): void
    {
        $connector = self::connectorUnderTest();
        if (!$connector instanceof FfiConnector) {
            self::markTestSkipped('The extension reads values in C.');
        }

        // No query makes a getter fail: liblbug's column types always match the values.
        // So hand the reader a STRING value and claim that it is an INT64.
        $database = $connector->openDatabase(':memory:', new Config());
        $connection = $connector->connect($database);
        $result = $connector->query($connection, 'RETURN "text" AS v');
        $ffi = (new \ReflectionProperty($connector, 'ffi'))->getValue($connector);
        $data = (new \ReflectionMethod($result, 'data'))->invoke($result);
        $tuple = $ffi->new('lbug_flat_tuple');
        $value = $ffi->new('lbug_value');
        $ffi->lbug_query_result_get_next(\FFI::addr($data), \FFI::addr($tuple));
        $ffi->lbug_flat_tuple_get_value(\FFI::addr($tuple), 0, \FFI::addr($value));

        try {
            $this->expectException(ConnectorException::class);
            $this->expectExceptionMessage('Could not read a int64_t value from the result.');
            (new ValueReader($ffi))->read($value, DataType::Int64);
        } finally {
            $ffi->lbug_value_destroy(\FFI::addr($value));
            $ffi->lbug_flat_tuple_destroy(\FFI::addr($tuple));
            $connector->closeResult($result);
            $connector->closeConnection($connection);
            $connector->closeDatabase($database);
        }
    }
}
