<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use FFI\CData;
use Ladybug\Config;
use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\FfiHandle;
use Ladybug\Exception\QueryException;
use Ladybug\Type\DataType;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Both connectors read the column types once per result and use them for every row, and the element
 * type once per list, from its first element that is not NULL. That is safe only while liblbug gives
 * every value the type of its column, and every element of a list the same type, so this asks liblbug
 * for the type of each value and compares. Check it again with every liblbug upgrade.
 *
 * The extension does not expose the type of a value, so liblbug is always asked through FFI,
 * whichever connector the suite runs on.
 */
final class ColumnTypeTest extends IntegrationTestCase
{
    /** @return iterable<string, array{string}> */
    public static function queries(): iterable
    {
        yield 'CASE with mixed branches' => [
            "UNWIND [0, 1, 2] AS i RETURN CASE i WHEN 0 THEN NULL WHEN 1 THEN 1 ELSE 2.5 END AS v",
        ];
        yield 'COALESCE' => ['UNWIND [NULL, 1, 2] AS i RETURN coalesce(i, 0.5) AS v'];
        yield 'list of mixed values' => ["UNWIND [1, 'a', true] AS v RETURN v"];
        yield 'UNION values with different tags' => [
            "UNWIND [union_value(a := 1), union_value(a := 2)] AS v RETURN v",
        ];
        yield 'nodes of two tables' => ['MATCH (n) RETURN n, n.v AS v ORDER BY n.id'];
        yield 'OPTIONAL MATCH without a match' => ['MATCH (a:A) OPTIONAL MATCH (a)-[r:R]->(b) RETURN r, b, b.v'];
        yield 'SERIAL column' => ['MATCH (c:C) RETURN c.id'];
        yield 'list that starts with NULL' => ['RETURN [NULL, 1, NULL, 2.5] AS v'];
        yield 'empty lists' => ['RETURN CAST([] AS STRING[]) AS a, [NULL, []] AS b'];
        yield 'nested lists' => ['RETURN [[NULL], [1.5], [], [NULL, 2]] AS v'];
    }

    public function testASerialColumnIsReadAsIntegers(): void
    {
        $this->connection->run('CREATE NODE TABLE C(id SERIAL, PRIMARY KEY(id))');
        $this->connection->run('UNWIND [1, 2] AS i CREATE (:C)');
        $result = $this->connection->query('MATCH (c:C) RETURN c.id AS id ORDER BY id');

        self::assertSame([DataType::Serial], $result->columnTypes());
        self::assertSame([0, 1], $result->fetchColumn());
    }

    public function testUnionAllRefusesBranchesOfDifferentTypes(): void
    {
        // The one place where two branches could feed one column with two types.
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Binder exception');

        $this->connection->query('RETURN 1 AS v UNION ALL RETURN 2.5 AS v');
    }

    #[DataProvider('queries')]
    public function testEveryValueHasTheTypeOfItsColumn(string $query): void
    {
        if (!FfiConnector::isAvailable()) {
            self::markTestSkipped('Asking liblbug for the type of a value takes FFI.');
        }
        $connector = new FfiConnector();

        /** @var \FFI $ffi */
        $ffi = (new \ReflectionProperty($connector, 'ffi'))->getValue($connector);
        $connection = $connector->connect($connector->openDatabase(':memory:', new Config()));
        foreach ([
            'CREATE NODE TABLE A(id INT64, v INT64, PRIMARY KEY(id))',
            'CREATE NODE TABLE B(id INT64, v DOUBLE, PRIMARY KEY(id))',
            'CREATE NODE TABLE C(id SERIAL, PRIMARY KEY(id))',
            'CREATE REL TABLE R(FROM A TO B)',
            'CREATE (:C)',
            'CREATE (:A {id: 1})',
            'CREATE (:B {id: 2, v: 2.5})',
        ] as $statement) {
            $connector->closeResult($connector->query($connection, $statement));
        }

        $result = $connector->query($connection, $query);
        self::assertInstanceOf(FfiHandle::class, $result);
        $address = \FFI::addr($result->data());
        $columnTypes = $connector->columnTypes($result);

        $rows = 0;
        while ($ffi->lbug_query_result_has_next($address)) {
            $tuple = $this->struct($ffi, 'lbug_flat_tuple');
            $ffi->lbug_query_result_get_next($address, \FFI::addr($tuple));
            foreach ($columnTypes as $i => $columnType) {
                $value = $this->struct($ffi, 'lbug_value');
                $ffi->lbug_flat_tuple_get_value(\FFI::addr($tuple), $i, \FFI::addr($value));
                // liblbug reports a SERIAL column as SERIAL, but its values as INT64. Both connectors
                // read SERIAL as a 64-bit integer, so that is the one safe difference.
                $expected = $columnType === DataType::Serial ? DataType::Int64 : $columnType;
                self::assertSame($expected->value, $this->typeOf($ffi, $value), "row {$rows}, column {$i}");
                if ($columnType === DataType::List && !$ffi->lbug_value_is_null(\FFI::addr($value))) {
                    $this->assertElementsShareAType($ffi, $value, "row {$rows}, column {$i}");
                }
                $ffi->lbug_value_destroy(\FFI::addr($value));
            }
            $ffi->lbug_flat_tuple_destroy(\FFI::addr($tuple));
            ++$rows;
        }

        self::assertGreaterThan(0, $rows);
        $connector->closeResult($result);
    }

    private function typeOf(\FFI $ffi, CData $value): int
    {
        $type = $this->struct($ffi, 'lbug_logical_type');
        $ffi->lbug_value_get_data_type(\FFI::addr($value), \FFI::addr($type));
        $id = $ffi->lbug_data_type_get_id(\FFI::addr($type));
        $ffi->lbug_data_type_destroy(\FFI::addr($type));

        return $id;
    }

    private function assertElementsShareAType(\FFI $ffi, CData $list, string $where): void
    {
        $size = $ffi->new('uint64_t');
        self::assertNotNull($size);
        $ffi->lbug_value_get_list_size(\FFI::addr($list), \FFI::addr($size));

        $first = null;
        for ($i = 0; $i < $size->cdata; ++$i) { // @phpstan-ignore property.notFound
            $element = $this->struct($ffi, 'lbug_value');
            $ffi->lbug_value_get_list_element(\FFI::addr($list), $i, \FFI::addr($element));
            if (!$ffi->lbug_value_is_null(\FFI::addr($element))) {
                $type = $this->typeOf($ffi, $element);
                $first ??= $type;
                self::assertSame($first, $type, "{$where}, element {$i}");
                if ($type === DataType::List->value) {
                    $this->assertElementsShareAType($ffi, $element, "{$where}, element {$i}");
                }
            }
            $ffi->lbug_value_destroy(\FFI::addr($element));
        }
    }

    private function struct(\FFI $ffi, string $type): CData
    {
        $struct = $ffi->new($type);
        self::assertNotNull($struct);

        return $struct;
    }
}
