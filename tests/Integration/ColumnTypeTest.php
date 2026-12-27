<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use FFI\CData;
use Ladybug\Config;
use Ladybug\Connector\Ffi\FfiConnector;
use Ladybug\Connector\Ffi\FfiHandle;
use Ladybug\Exception\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Both connectors read the column types once per result and use them for every row. That is safe
 * only while liblbug gives every value the type of its column, so this asks liblbug for the type
 * of each value and compares. Check it again with every liblbug upgrade.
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
            'CREATE REL TABLE R(FROM A TO B)',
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
                $type = $this->struct($ffi, 'lbug_logical_type');
                $ffi->lbug_flat_tuple_get_value(\FFI::addr($tuple), $i, \FFI::addr($value));
                $ffi->lbug_value_get_data_type(\FFI::addr($value), \FFI::addr($type));
                self::assertSame(
                    $columnType->value,
                    $ffi->lbug_data_type_get_id(\FFI::addr($type)),
                    "row {$rows}, column {$i}",
                );
                $ffi->lbug_data_type_destroy(\FFI::addr($type));
                $ffi->lbug_value_destroy(\FFI::addr($value));
            }
            $ffi->lbug_flat_tuple_destroy(\FFI::addr($tuple));
            ++$rows;
        }

        self::assertGreaterThan(0, $rows);
        $connector->closeResult($result);
    }

    private function struct(\FFI $ffi, string $type): CData
    {
        $struct = $ffi->new($type);
        self::assertNotNull($struct);

        return $struct;
    }
}
