<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\Exception\ConnectorException;
use Ladybug\Exception\LadybugException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;
use Ladybug\QueryResult;
use Ladybug\Tests\Fake\FakeConnector;
use Ladybug\Tests\Fake\FakeHandle;
use Ladybug\Type\DataType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the row-shaping logic against a fake connector, so the assertions describe
 * this library's behaviour rather than liblbug's.
 */
#[CoversClass(QueryResult::class)]
final class QueryResultTest extends TestCase
{
    private FakeConnector $connector;

    protected function setUp(): void
    {
        $this->connector = new FakeConnector();
    }

    /**
     * @param list<list<mixed>> $rows
     * @param list<string> $columns
     */
    private function resultOf(array $rows, array $columns = ['name', 'age']): QueryResult
    {
        $this->connector->willReturn($rows, $columns);

        return new QueryResult($this->connector, new FakeHandle('result'), 'MATCH (n) RETURN n');
    }

    public function testFetchRowKeysValuesByColumnName(): void
    {
        $result = $this->resultOf([['Ada', 36]]);

        self::assertSame(['name' => 'Ada', 'age' => 36], $result->fetchRow());
        self::assertNull($result->fetchRow(), 'a second call is past the end');
    }

    public function testFetchNumericKeepsPositions(): void
    {
        self::assertSame(['Ada', 36], $this->resultOf([['Ada', 36]])->fetchNumeric());
    }

    public function testFetchOneReturnsTheFirstColumnOfTheNextRow(): void
    {
        self::assertSame('Ada', $this->resultOf([['Ada', 36]])->fetchOne());
    }

    public function testFetchOneReturnsNullOnAnEmptyResult(): void
    {
        self::assertNull($this->resultOf([])->fetchOne());
    }

    public function testFetchAllReturnsEveryRemainingRow(): void
    {
        $result = $this->resultOf([['Ada', 36], ['Piotr', 40]]);

        self::assertSame([
            ['name' => 'Ada', 'age' => 36],
            ['name' => 'Piotr', 'age' => 40],
        ], $result->fetchAll());
    }

    public function testFetchColumnFlattensByIndex(): void
    {
        self::assertSame(['Ada', 'Piotr'], $this->resultOf([['Ada', 36], ['Piotr', 40]])->fetchColumn());
        self::assertSame([36, 40], $this->resultOf([['Ada', 36], ['Piotr', 40]])->fetchColumn(1));
    }

    public function testFetchColumnFlattensByName(): void
    {
        self::assertSame([36, 40], $this->resultOf([['Ada', 36], ['Piotr', 40]])->fetchColumn('age'));
    }

    public function testFetchColumnRejectsAnUnknownName(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/No column named "nope".*name, age/s');

        $this->resultOf([['Ada', 36]])->fetchColumn('nope');
    }

    public function testFetchColumnRejectsAnOutOfRangeIndex(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/out of range/');

        $this->resultOf([['Ada', 36]])->fetchColumn(5);
    }

    public function testFetchAllKeyedByIndexesRowsByAColumn(): void
    {
        $rows = $this->resultOf([['Ada', 36], ['Piotr', 40]])->fetchAllKeyedBy('name');

        self::assertSame(['Ada', 'Piotr'], array_keys($rows));
        self::assertSame(40, $rows['Piotr']['age']);
    }

    public function testFetchAllKeyedByRejectsAnUnusableKeyType(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/not usable as array keys/');

        $this->resultOf([[[1, 2], 36]])->fetchAllKeyedBy('name');
    }

    public function testFetchAllKeyedByReportsANullKeyAsAnUnusableType(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage(
            "Cannot key rows by column 'name': values of type null are not usable as array keys.",
        );

        $this->resultOf([[null, 36]])->fetchAllKeyedBy('name');
    }

    public function testFetchAllKeyedByRejectsAnOutOfRangeIndex(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Column 5 is out of range.');

        $this->resultOf([['Ada', 36]])->fetchAllKeyedBy(5);
    }

    public function testIterationStreamsRowsInOrder(): void
    {
        $result = $this->resultOf([['Ada', 36], ['Piotr', 40]]);

        self::assertSame([
            0 => ['name' => 'Ada', 'age' => 36],
            1 => ['name' => 'Piotr', 'age' => 40],
        ], iterator_to_array($result));
    }

    public function testDuplicateColumnNamesAreSuffixed(): void
    {
        $result = $this->resultOf([['Ada', 'Ada']], ['name', 'name']);

        self::assertSame(['name' => 'Ada', 'name#2' => 'Ada'], $result->fetchRow());
    }

    public function testEveryFetchedRowKeepsTheSuffixedNames(): void
    {
        $result = $this->resultOf([['Ada', 'Lovelace'], ['Alan', 'Turing']], ['name', 'name']);

        self::assertSame(['name' => 'Ada', 'name#2' => 'Lovelace'], $result->fetchRow());
        self::assertSame(['name' => 'Alan', 'name#2' => 'Turing'], $result->fetchRow());
    }

    public function testASuffixNeverTakesTheNameOfARealColumn(): void
    {
        $result = $this->resultOf([[1, 2, 3]], ['a', 'a', 'a#2']);

        $expected = ['a' => 1, 'a#3' => 2, 'a#2' => 3];
        self::assertSame($expected, $result->fetchRow());
        self::assertSame([$expected], $result->reset()->fetchAll());
        self::assertSame([1 => $expected], $result->reset()->fetchAllKeyedBy('a'));
        self::assertSame([$expected], iterator_to_array($result->reset()));
    }

    /** @return iterable<string, array{string, int}> */
    public static function uniqueNames(): iterable
    {
        yield 'first occurrence' => ['a', 1];
        yield 'suffixed repeat' => ['a#3', 2];
        yield 'real column that looks like a suffix' => ['a#2', 3];
    }

    #[DataProvider('uniqueNames')]
    public function testAColumnIsFoundByTheNameARowHasForIt(string $name, int $value): void
    {
        $result = $this->resultOf([[1, 2, 3]], ['a', 'a', 'a#2']);

        self::assertSame([$value], $result->fetchColumn($name));
        self::assertSame([$value => ['a' => 1, 'a#3' => 2, 'a#2' => 3]], $result->reset()->fetchAllKeyedBy($name));
    }

    public function testAnUnknownNameErrorListsTheNamesOfARow(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('No column named "nope". The result has: a, a#2.');

        $this->resultOf([[1, 2]], ['a', 'a'])->fetchColumn('nope');
    }

    /** @return iterable<string, array{string}> */
    public static function fetchesByName(): iterable
    {
        yield 'fetchColumn' => ['fetchColumn'];
        yield 'fetchAllKeyedBy' => ['fetchAllKeyedBy'];
    }

    /** The column names are cached by then, so the lookup has to check the result itself. */
    #[DataProvider('fetchesByName')]
    public function testAClosedResultIsReportedBeforeAnUnknownName(string $method): void
    {
        $result = $this->resultOf([['Ada', 36]]);
        $result->fetchAll();
        $result->close();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('This query result is closed.');

        $result->{$method}('nope');
    }

    public function testAnOutOfRangeErrorListsTheNamesOfARow(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Column 5 is out of range; the result has 2 column(s): a, a#2.');

        $this->resultOf([[1, 2]], ['a', 'a'])->fetchColumn(5);
    }

    public function testASuffixNeverTakesAnEarlierColumnName(): void
    {
        $result = $this->resultOf([[1, 2, 3, 4, 5]], ['a#2', 'a', 'a', 'a', 'a#2']);

        self::assertSame(['a#2' => 1, 'a' => 2, 'a#3' => 3, 'a#4' => 4, 'a#2#2' => 5], $result->fetchRow());
    }

    public function testConsumptionIsTrackedAndResetRewinds(): void
    {
        $result = $this->resultOf([['Ada', 36]]);

        self::assertFalse($result->isConsumed());
        $result->fetchAll();
        self::assertTrue($result->isConsumed());

        $result->reset();
        self::assertFalse($result->isConsumed());
        self::assertCount(1, $result->fetchAll(), 'rows are readable again after reset()');
        self::assertContains('rewind', $this->connector->calls);
    }

    public function testCountReportsTheRowCount(): void
    {
        self::assertCount(2, $this->resultOf([['Ada', 36], ['Piotr', 40]]));
    }

    public function testCountRefusesARowCountThatWrappedNegative(): void
    {
        $result = $this->resultOf([]);
        $this->connector->rowCount = -1;

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('The row count does not fit in a PHP int.');

        $result->count();
    }

    public function testColumnTypesAreMappedToTheEnum(): void
    {
        self::assertSame([DataType::Int64, DataType::Int64], $this->resultOf([])->columnTypes());
    }

    public function testSummaryIsPassedThrough(): void
    {
        self::assertSame(['compilingTimeMs' => 0.1, 'executionTimeMs' => 0.2], $this->resultOf([])->summary());
    }

    public function testStringificationRendersATable(): void
    {
        $rendered = (string) $this->resultOf([['Ada', 36], ['Piotr', null]]);

        self::assertSame("name | age\nAda | 36\nPiotr | NULL", $rendered);
    }

    /** @return iterable<string, array{int}> */
    public static function fetchedBeforeACast(): iterable
    {
        yield 'no row' => [0];
        yield 'one row' => [1];
        yield 'all rows but one' => [2];
        yield 'all rows' => [3];
        yield 'past the end' => [4];
    }

    #[DataProvider('fetchedBeforeACast')]
    public function testStringificationShowsEveryRowAndKeepsTheCursor(int $fetched): void
    {
        $result = $this->resultOf([[1], [2], [3]], ['a']);
        for ($i = 0; $i < $fetched; ++$i) {
            $result->fetchRow();
        }

        foreach (['first cast', 'second cast'] as $cast) {
            self::assertSame("a\n1\n2\n3", (string) $result, $cast);
        }

        self::assertSame($fetched > 3, $result->isConsumed());
        self::assertSame(\array_slice([1, 2, 3], $fetched), $result->fetchColumn());
    }

    public function testACastInEveryIterationDoesNotChangeTheLoop(): void
    {
        $result = $this->resultOf([[1], [2], [3]], ['a']);

        $seen = [];
        foreach ($result as $row) {
            $seen[] = $row['a'];
            self::assertNotSame('', (string) $result);
            self::assertLessThan(10, \count($seen), 'the loop does not end');
        }

        self::assertSame([1, 2, 3], $seen);
    }

    /** @return iterable<string, array{int, int, \RuntimeException}> */
    public static function failingRows(): iterable
    {
        foreach ([new ConnectorException('Bad row.'), new TypeException('Bad row.')] as $error) {
            $class = $error::class;

            yield "first row, cursor at the start, {$class}" => [0, 0, $error];
            yield "later row, cursor at the start, {$class}" => [0, 1, $error];
            yield "row after the cursor, {$class}" => [1, 2, $error];
            yield "row before the cursor, {$class}" => [2, 0, $error];
            yield "row before the end, {$class}" => [3, 1, $error];
        }
    }

    #[DataProvider('failingRows')]
    public function testACastThatFailsKeepsTheCursor(int $fetched, int $failingRow, \RuntimeException $error): void
    {
        $result = $this->resultOf([[1], [2], [3]], ['a']);
        $this->connector->failingRow = $failingRow;
        $this->connector->rowError = $error;
        for ($i = 0; $i < $fetched; ++$i) {
            try {
                $result->fetchRow();
            } catch (LadybugException) {
                // The cursor passes the row that fails.
            }
        }

        try {
            self::fail('Cast with a failing row: ' . $result);
        } catch (LadybugException $e) {
            self::assertSame($error, $e);
        }

        $this->connector->failingRow = null;
        self::assertSame(\array_slice([1, 2, 3], $fetched), $result->fetchColumn());
    }

    public function testASecondForeachIsEmpty(): void
    {
        $result = $this->resultOf([['Ada', 36]]);

        self::assertCount(1, iterator_to_array($result));
        self::assertSame([], iterator_to_array($result));
    }

    public function testStringificationOfAClosedResultThrows(): void
    {
        $result = $this->resultOf([['Ada', 36]]);
        $result->columnNames();
        $result->close();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('This query result is closed.');

        self::fail('Cast of a closed result: ' . $result);
    }

    public function testClosingIsIdempotentAndBlocksFurtherUse(): void
    {
        $result = $this->resultOf([['Ada', 36]]);
        $result->close();
        $result->close();

        self::assertSame(1, array_count_values($this->connector->calls)['closeResult']);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/closed/');
        $result->fetchOne();
    }

    /**
     * The head of a chain owns the C-side memory of the others, so whatever the close order,
     * each link is released exactly once and the head last.
     *
     * @param list<int> $order
     */
    #[DataProvider('closeOrders')]
    public function testEveryResultOfAChainIsReleasedOnceAndTheHeadLast(array $order): void
    {
        $this->connector->nextResultSets = 2;
        $head = $this->resultOf([]);
        $middle = $head->nextResultSet();
        self::assertNotNull($middle);
        $tail = $middle->nextResultSet();
        self::assertNotNull($tail);
        $chain = [$head, $middle, $tail];
        $handles = array_map(
            static fn(QueryResult $link): mixed => (new \ReflectionProperty($link, 'handle'))->getValue($link),
            $chain,
        );
        unset($head, $middle, $tail);

        foreach ($order as $link) {
            $chain[$link]->close();
        }
        unset($chain);
        gc_collect_cycles();

        $released = $this->connector->closedResults;
        self::assertEqualsCanonicalizing(array_map(spl_object_id(...), $handles), array_map(spl_object_id(...), $released));
        self::assertSame($handles[0], $released[2]);
    }

    /** @return iterable<string, array{list<int>}> */
    public static function closeOrders(): iterable
    {
        yield 'head first' => [[0, 1, 2]];
        yield 'tail first' => [[2, 1, 0]];
        yield 'middle first' => [[1, 0, 2]];
        yield 'only unset' => [[]];
    }

    /** A link per statement of a script: destroying the chain must not recurse per link. */
    public function testALongChainCanBeDroppedWithoutBeingClosed(): void
    {
        $links = 100_000;
        $this->connector->nextResultSets = $links - 1;
        $chain = [$this->resultOf([])];
        while (($next = $chain[array_key_last($chain)]->nextResultSet()) instanceof QueryResult) {
            $chain[] = $next;
        }
        unset($next);

        unset($chain);

        self::assertCount($links, $this->connector->closedResults);
        self::assertCount($links, array_unique(array_map(spl_object_id(...), $this->connector->closedResults)));
    }

    public function testTheFailingCypherIsCarriedOnTheException(): void
    {
        $result = $this->resultOf([]);
        $result->close();

        $thrown = null;
        try {
            $result->fetchOne();
        } catch (QueryException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'expected a QueryException');
        self::assertSame('MATCH (n) RETURN n', $thrown->cypher);
        self::assertStringContainsString('MATCH (n) RETURN n', (string) $thrown);
    }
}
