<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Exception\QueryException;
use Ladybug\QueryResult;
use Ladybug\Type\Node;
use Ladybug\Type\Rel;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(QueryResult::class)]
final class ResultApiTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPersonSchema();
        $this->connection->run("CREATE (:Person {name: 'Ada', age: 36})");
        $this->connection->run("CREATE (:Person {name: 'Piotr', age: 40})");
    }

    public function testColumnNamesComeBackAsWritten(): void
    {
        $result = $this->connection->query('MATCH (p:Person) RETURN p.name, p.age AS years');

        self::assertSame(['p.name', 'years'], $result->columnNames());
    }

    public function testForeachStreamsEveryRow(): void
    {
        $names = [];
        foreach ($this->connection->query('MATCH (p:Person) RETURN p.name ORDER BY p.name') as $index => $row) {
            $names[$index] = $row['p.name'];
        }

        self::assertSame(['Ada', 'Piotr'], $names);
    }

    public function testCountReportsTheNumberOfRows(): void
    {
        self::assertCount(2, $this->connection->query('MATCH (p:Person) RETURN p.name'));
    }

    public function testSummaryReportsTimings(): void
    {
        $summary = $this->connection->query('MATCH (p:Person) RETURN p.name')->summary();

        self::assertGreaterThanOrEqual(0.0, $summary['compilingTimeMs']);
        self::assertGreaterThanOrEqual(0.0, $summary['executionTimeMs']);
    }

    public function testResetRewindsTheCursor(): void
    {
        $result = $this->connection->query('MATCH (p:Person) RETURN p.name ORDER BY p.name');

        self::assertCount(2, $result->fetchAllNumeric());
        self::assertCount(0, $result->fetchAllNumeric(), 'a consumed result yields nothing');
        self::assertCount(2, $result->reset()->fetchAllNumeric());
    }

    public function testFetchAllKeyedByBuildsALookupTable(): void
    {
        $byName = $this->connection->query('MATCH (p:Person) RETURN p.name, p.age')->fetchAllKeyedBy('p.name');

        self::assertSame(['Ada', 'Piotr'], array_keys($byName));
        self::assertSame(40, $byName['Piotr']['p.age']);
    }

    public function testFetchAllKeyedByReportsANullKeyAsAnUnusableType(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage(
            "Cannot key rows by column 'k': values of type null are not usable as array keys.",
        );

        $this->connection->query('RETURN null AS k, 1 AS v')->fetchAllKeyedBy('k');
    }

    public function testDuplicateColumnNamesAreDisambiguated(): void
    {
        $row = $this->connection->query('MATCH (p:Person) RETURN p.name, p.name LIMIT 1')->fetchRow();

        self::assertSame(['p.name', 'p.name#2'], array_keys((array) $row));
    }

    public function testASuffixNeverTakesTheNameOfARealColumn(): void
    {
        $row = $this->connection->query('RETURN 1 AS a, 2 AS a, 3 AS `a#2`')->fetchRow();

        self::assertSame(['a' => 1, 'a#3' => 2, 'a#2' => 3], $row);
    }

    public function testAColumnIsFoundByTheNameARowHasForIt(): void
    {
        $result = $this->connection->query('RETURN 1 AS a, 2 AS a, 3 AS `a#2`');

        self::assertSame([2], $result->fetchColumn('a#3'));
        self::assertSame([3 => ['a' => 1, 'a#3' => 2, 'a#2' => 3]], $result->reset()->fetchAllKeyedBy('a#2'));
    }

    public function testSeveralStatementsInOneCallProduceSeveralResults(): void
    {
        $results = $this->connection->queryMultiple('RETURN 1 AS a; RETURN 2 AS b; RETURN 3 AS c');

        self::assertCount(3, $results);
        self::assertSame([1, 2, 3], array_map(static fn(QueryResult $r): mixed => $r->fetchOne(), $results));
    }

    public function testAnEmptyResultIsHandled(): void
    {
        $result = $this->connection->query("MATCH (p:Person) WHERE p.name = 'nobody' RETURN p.name");

        self::assertCount(0, $result);
        self::assertNull($result->fetchRow());
        self::assertSame([], $result->fetchAll());
    }

    public function testStringificationShowsEveryRowAndKeepsTheCursor(): void
    {
        $result = $this->connection->query('UNWIND [1, 2, 3] AS a RETURN a');

        foreach ([0, 1, 2, 3] as $fetched) {
            $result->reset();
            for ($i = 0; $i < $fetched; ++$i) {
                $result->fetchRow();
            }

            foreach (['first cast', 'second cast'] as $cast) {
                self::assertSame("a\n1\n2\n3", (string) $result, "{$cast} after {$fetched}");
            }

            self::assertSame(\array_slice([1, 2, 3], $fetched), $result->fetchColumn(), "after {$fetched}");
        }

        self::assertTrue($result->isConsumed());
        self::assertSame("a\n1\n2\n3", (string) $result);
        self::assertTrue($result->isConsumed());
        self::assertNull($result->fetchRow());
    }

    public function testACastInEveryIterationDoesNotChangeTheLoop(): void
    {
        $result = $this->connection->query('UNWIND [1, 2, 3] AS a RETURN a');

        $seen = [];
        foreach ($result as $row) {
            $seen[] = $row['a'];
            self::assertSame("a\n1\n2\n3", (string) $result);
            self::assertLessThan(10, \count($seen), 'the loop does not end');
        }

        self::assertSame([1, 2, 3], $seen);
    }

    public function testACastBetweenFetchRowAndFetchAll(): void
    {
        $result = $this->connection->query('UNWIND [1, 2, 3] AS a RETURN a');

        self::assertSame(['a' => 1], $result->fetchRow());
        self::assertSame("a\n1\n2\n3", (string) $result);
        self::assertSame([['a' => 2], ['a' => 3]], $result->fetchAll());
    }

    public function testACastLeavesTheOtherResultsOfAChainAlone(): void
    {
        $first = $this->connection->query('UNWIND [1, 2] AS a RETURN a; UNWIND [3, 4] AS b RETURN b');
        $first->fetchRow();
        self::assertSame("a\n1\n2", (string) $first);

        $second = $first->nextResultSet();
        self::assertNotNull($second);
        self::assertSame(3, $second->fetchOne());
        self::assertSame("a\n1\n2", (string) $first);
        self::assertSame("b\n3\n4", (string) $second);
        self::assertSame(4, $second->fetchOne());
        self::assertNull($second->nextResultSet());
        self::assertSame(2, $first->fetchOne());
    }

    public function testAWriteResultWithoutRowsCanBeCast(): void
    {
        $result = $this->connection->query("CREATE (:Person {name: 'Eve', age: 1})");

        self::assertCount(0, $result);
        $text = (string) $result;
        self::assertSame($text, (string) $result);
        self::assertNull($result->fetchRow());
    }

    public function testStringificationRendersATable(): void
    {
        $rendered = (string) $this->connection->query('MATCH (p:Person) RETURN p.name, p.age ORDER BY p.name');

        self::assertSame("p.name | p.age\nAda | 36\nPiotr | 40", $rendered);
    }

    public function testNestedValuesOfDifferentSizesKeepEveryElement(): void
    {
        $row = $this->connection->query(
            "RETURN [[1, 2, 3], [4], [], [5, 6]] AS lists, "
            . "[{a: [1, 2], b: 'x'}, {a: [3], b: 'y'}] AS structs, "
            . "map(['k', 'l'], [[1], [2, 3]]) AS m",
        )->fetchNumeric();

        self::assertSame([
            [[1, 2, 3], [4], [], [5, 6]],
            [['a' => [1, 2], 'b' => 'x'], ['a' => [3], 'b' => 'y']],
            ['k' => [1], 'l' => [2, 3]],
        ], $row);
    }

    public function testInterleavedResultsAndKeptValuesAreNotOverwritten(): void
    {
        $query = static fn(int $from): string => "UNWIND range({$from}, {$from} + 1) AS i "
            . "RETURN i, 'row-' + cast(i AS STRING), date('2024-01-01') + i, [i, i + 1], {n: i}";
        $first = $this->connection->query($query(1));
        $second = $this->connection->query($query(10));

        $rows = [$first->fetchNumeric(), $second->fetchNumeric(), $first->fetchNumeric(), $second->fetchNumeric()];

        foreach ([1, 10, 2, 11] as $at => $i) {
            $row = (array) $rows[$at];
            self::assertInstanceOf(\DateTimeImmutable::class, $row[2]);
            $row[2] = $row[2]->format('Y-m-d');
            self::assertSame(
                [$i, "row-{$i}", \sprintf('2024-01-%02d', $i + 1), [$i, $i + 1], ['n' => $i]],
                $row,
            );
        }
    }

    /** A one-element list ahead of further properties: its size must not end the property loop. */
    public function testAShortListPropertyDoesNotTruncateNodeProperties(): void
    {
        $this->connection->run('CREATE NODE TABLE Tagged(id INT64, tags INT64[], a INT64, b INT64, PRIMARY KEY(id))');
        $this->connection->run('CREATE (:Tagged {id: 1, tags: [2], a: 3, b: 4})');

        $node = $this->connection->query('MATCH (t:Tagged) RETURN t')->fetchOne();

        self::assertInstanceOf(Node::class, $node);
        self::assertSame(['id' => 1, 'tags' => [2], 'a' => 3, 'b' => 4], $node->properties);
    }

    public function testAShortListPropertyDoesNotTruncateRelProperties(): void
    {
        $this->connection->run('CREATE REL TABLE Tagged(FROM Person TO Person, tags INT64[], a INT64, b INT64)');
        $this->connection->run(
            "MATCH (x:Person {name: 'Ada'}), (y:Person {name: 'Piotr'}) CREATE (x)-[:Tagged {tags: [2], a: 3, b: 4}]->(y)",
        );

        $rel = $this->connection->query('MATCH ()-[t:Tagged]->() RETURN t')->fetchOne();

        self::assertInstanceOf(Rel::class, $rel);
        self::assertSame(['tags' => [2], 'a' => 3, 'b' => 4], $rel->properties);
    }
}
