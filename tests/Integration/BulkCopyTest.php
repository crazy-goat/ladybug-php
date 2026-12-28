<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Connection;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `Connection::copyInto()` against a real database, on whichever backend is under test.
 *
 * The CSV dialect is pinned by CsvSpoolTest; what these check is that the same values come
 * back out of liblbug unchanged. A bulk loader that quietly writes NULL where the caller
 * passed an empty string, or rounds a float, is worse than no bulk loader.
 */
final class BulkCopyTest extends IntegrationTestCase
{
    public function testAssociativeRowsAreCopiedByColumnName(): void
    {
        $this->createPeople();

        $copied = $this->connection->copyInto('Bulk', [
            ['name' => 'Ada', 'age' => 36],
            ['name' => 'Alan', 'age' => 41],
        ]);

        self::assertSame(2, $copied);
        self::assertSame(
            [['b.name' => 'Ada', 'b.age' => 36], ['b.name' => 'Alan', 'b.age' => 41]],
            $this->connection->query('MATCH (b:Bulk) RETURN b.name, b.age ORDER BY b.name')->fetchAll(),
        );
    }

    public function testColumnOrderFollowsTheKeysNotTheTable(): void
    {
        // The column list is built from the first row's keys, so a caller whose array happens
        // to be in a different order than the DDL still gets their values in the right places.
        $this->createPeople();

        $this->connection->copyInto('Bulk', [['age' => 36, 'name' => 'Ada']]);

        self::assertSame(
            [['b.name' => 'Ada', 'b.age' => 36]],
            $this->connection->query('MATCH (b:Bulk) RETURN b.name, b.age')->fetchAll(),
        );
    }

    public function testPositionalRowsUseTheTablesOwnOrder(): void
    {
        $this->createPeople();

        $this->connection->copyInto('Bulk', [['Ada', 36], ['Alan', 41]]);

        self::assertSame(
            ['Ada', 'Alan'],
            $this->connection->query('MATCH (b:Bulk) RETURN b.name ORDER BY b.age')->fetchColumn('b.name'),
        );
    }

    public function testAnExplicitColumnListCopiesASubset(): void
    {
        $this->connection->run('CREATE NODE TABLE Partial(id INT64, name STRING, note STRING, PRIMARY KEY(id))');

        $this->connection->copyInto('Partial', [[1, 'Ada'], [2, 'Alan']], columns: ['id', 'name']);

        $rows = $this->connection->query('MATCH (p:Partial) RETURN p.name, p.note ORDER BY p.id')->fetchAll();

        self::assertSame([['p.name' => 'Ada', 'p.note' => null], ['p.name' => 'Alan', 'p.note' => null]], $rows);
    }

    public function testEveryValueTypeSurvivesTheRoundTrip(): void
    {
        $this->connection->run(
            'CREATE NODE TABLE Wide(id INT64, s STRING, f DOUBLE, b BOOLEAN, d DATE, ts TIMESTAMP, PRIMARY KEY(id))',
        );

        $rows = [
            [1, 'plain', 1.5, true, new \DateTimeImmutable('1815-12-10'), new \DateTimeImmutable('2024-05-06 07:08:09.123456')],
            [2, 'Smith, John', -0.5, false, null, null],
            [3, "two\nlines", 0.1 + 0.2, true, null, null],
            [4, 'say "hi"', 2.0, false, null, null],
            [5, 'tiny', 1.0E-300, true, null, null],
            [6, null, 1.0E+300, false, null, null],
        ];

        self::assertSame(6, $this->connection->copyInto('Wide', $rows));

        $back = $this->connection
            ->query('MATCH (w:Wide) RETURN w.id, w.s, w.f, w.b, w.d, w.ts ORDER BY w.id')
            ->fetchAll();

        self::assertSame('plain', $back[0]['w.s']);
        self::assertSame('Smith, John', $back[1]['w.s']);
        self::assertSame("two\nlines", $back[2]['w.s'], 'a quoted newline needs a serial read');
        self::assertSame('say "hi"', $back[3]['w.s']);
        self::assertSame('tiny', $back[4]['w.s']);
        self::assertNull($back[5]['w.s'], 'NULL must not arrive as an empty string');

        self::assertSame(0.1 + 0.2, $back[2]['w.f'], 'floats must round-trip exactly');
        self::assertSame(1.0E-300, $back[4]['w.f']);
        self::assertSame(1.0E+300, $back[5]['w.f']);

        self::assertTrue($back[0]['w.b']);
        self::assertFalse($back[1]['w.b']);

        self::assertSame('1815-12-10', $back[0]['w.d']?->format('Y-m-d'));
        self::assertSame('2024-05-06 07:08:09.123456', $back[0]['w.ts']?->format('Y-m-d H:i:s.u'));
        self::assertNull($back[1]['w.d']);
    }

    public function testRelationshipsAreCopiedFromKeysInTheFirstTwoColumns(): void
    {
        $this->createPeople();
        $this->connection->copyInto('Bulk', [['Ada', 36], ['Alan', 41]]);
        $this->connection->run('CREATE REL TABLE BulkKnows(FROM Bulk TO Bulk, since INT64)');

        self::assertSame(1, $this->connection->copyInto('BulkKnows', [['Ada', 'Alan', 2001]]));
        self::assertSame(
            [['a.name' => 'Ada', 'k.since' => 2001, 'b.name' => 'Alan']],
            $this->connection
                ->query('MATCH (a:Bulk)-[k:BulkKnows]->(b:Bulk) RETURN a.name, k.since, b.name')
                ->fetchAll(),
        );
    }

    public function testALargeBatchIsCopiedInOneGo(): void
    {
        $this->createPeople();

        $rows = [];
        for ($i = 0; $i < 5_000; ++$i) {
            $rows[] = ['name' => "person-{$i}", 'age' => $i % 90];
        }

        self::assertSame(5_000, $this->connection->copyInto('Bulk', $rows));
        self::assertSame(5_000, $this->connection->query('MATCH (b:Bulk) RETURN count(*)')->fetchOne());
    }

    public function testAGeneratorIsAcceptedWithoutMaterialising(): void
    {
        // The point of a bulk API is not needing the whole batch in memory at once.
        $this->createPeople();

        $rows = (static function (): \Generator {
            for ($i = 0; $i < 100; ++$i) {
                yield ['name' => "gen-{$i}", 'age' => $i];
            }
        })();

        self::assertSame(100, $this->connection->copyInto('Bulk', $rows));
    }

    public function testAnEmptyBatchDoesNothing(): void
    {
        $this->createPeople();

        self::assertSame(0, $this->connection->copyInto('Bulk', []));
        self::assertSame(0, $this->connection->query('MATCH (b:Bulk) RETURN count(*)')->fetchOne());
    }

    public function testARowMissingAColumnNamesItAndTheRowNumber(): void
    {
        $this->createPeople();

        try {
            $this->connection->copyInto('Bulk', [
                ['name' => 'Ada', 'age' => 36],
                ['name' => 'Alan'],
            ]);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString('Row 2', $message);
        self::assertStringContainsString('age', $message);
    }

    /** @return iterable<string, array{list<array<array-key, mixed>>, list<string>|null, string}> */
    public static function batchesOfMixedShape(): iterable
    {
        $keyed = ['age' => 36, 'name' => 'Ada'];

        yield 'positional after keyed' => [[$keyed, ['Alan', 41]], null, 'Row 2'];
        yield 'keyed after positional' => [[['Ada', 36], ['age' => 41, 'name' => 'Alan']], null, 'Row 2'];
        yield 'one row with both kinds of key' => [[['Ada', 'age' => 36]], null, 'Row 1'];
        yield 'a later row with both kinds of key' => [[$keyed, ['name' => 'Alan', 0 => 41]], null, 'Row 2'];
        yield 'positional after keyed, with columns' => [[$keyed, ['Alan', 41]], ['name', 'age'], 'Row 2'];
        yield 'keyed after positional, with columns' => [[['Ada', 36], $keyed], ['name', 'age'], 'Row 2'];
        yield 'short positional row' => [[['Ada', 36], ['Alan']], null, 'Row 2'];
        yield 'long positional row' => [[['Ada', 36], ['Alan', 41, 1]], null, 'Row 2'];
        yield 'first row narrower than the columns' => [[['Ada']], ['name', 'age'], 'Row 1'];
        yield 'first row one wider than the columns' => [[['Ada', 36, null]], ['name', 'age'], 'Row 1'];
        yield 'keyed row after positional with empty columns' => [[['Ada', 36], $keyed], [], 'Row 2'];
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     * @param list<string>|null             $columns
     */
    #[DataProvider('batchesOfMixedShape')]
    public function testARowOfAnotherShapeIsRefusedWithItsNumber(array $rows, ?array $columns, string $row): void
    {
        $this->createPeople();

        try {
            $this->connection->copyInto('Bulk', $rows, $columns);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($row, $e->getMessage());
        }

        self::assertSame(0, $this->connection->query('MATCH (b:Bulk) RETURN count(*)')->fetchOne());
    }

    public function testKeyedRowsWithEmptyColumnsAreStillCopiedByName(): void
    {
        $this->createPeople();

        $this->connection->copyInto('Bulk', [['age' => 36, 'name' => 'Ada']], []);

        self::assertSame(
            [['b.name' => 'Ada', 'b.age' => 36]],
            $this->connection->query('MATCH (b:Bulk) RETURN b.name, b.age')->fetchAll(),
        );
    }

    public function testRelationshipRowsMayCarryAnExplicitPropertyList(): void
    {
        // The two keys come on top of the listed columns.
        $this->createPeople();
        $this->connection->copyInto('Bulk', [['Ada', 36], ['Alan', 41]]);
        $this->connection->run('CREATE REL TABLE BulkKnows(FROM Bulk TO Bulk, since INT64)');

        self::assertSame(1, $this->connection->copyInto('BulkKnows', [['Ada', 'Alan', 2001]], ['since']));
    }

    public function testAnEmptyStringIsStoredInEveryColumnPosition(): void
    {
        $this->connection->run('CREATE NODE TABLE Text(a STRING, b STRING, c STRING, id INT64, PRIMARY KEY(id))');
        $empty = $this->stringableReturning('');

        $this->connection->copyInto('Text', [['', 'x', 'x', 1], ['x', $empty, 'x', 2], ['x', 'x', '', 3]]);
        $this->connection->copyInto('Text', [['c' => '', 'id' => 4, 'b' => null, 'a' => '']]);
        $this->connection->copyInto('Text', [['', 5]], ['b', 'id']);

        self::assertSame(
            [['', 'x', 'x'], ['x', '', 'x'], ['x', 'x', ''], ['', null, ''], [null, '', null]],
            array_map(
                array_values(...),
                $this->connection->query('MATCH (t:Text) RETURN t.a, t.b, t.c ORDER BY t.id')->fetchAll(),
            ),
        );
    }

    public function testAnEmptyStringIsStoredInATableWithOneColumn(): void
    {
        $this->connection->run('CREATE NODE TABLE One(s STRING, PRIMARY KEY(s))');

        self::assertSame(1, $this->connection->copyInto('One', [['']]));
        self::assertSame([''], $this->connection->query('MATCH (o:One) RETURN o.s')->fetchColumn('o.s'));
    }

    public function testASerialColumnIsNotCountedForPositionalRows(): void
    {
        $this->connection->run('CREATE NODE TABLE Numbered(a STRING, id SERIAL, b INT64, PRIMARY KEY(id))');

        $this->connection->copyInto('Numbered', [['', 2]]);

        self::assertSame(
            [['n.a' => '', 'n.b' => 2]],
            $this->connection->query('MATCH (n:Numbered) RETURN n.a, n.b')->fetchAll(),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function columnTypesThatCannotHoldAnEmptyString(): iterable
    {
        $types = [
            'INT64', 'INT128', 'DOUBLE', 'DECIMAL(5,2)', 'BOOL', 'DATE', 'TIMESTAMP', 'INTERVAL', 'UUID', 'BLOB',
            'STRING[]', 'STRING[2]', 'STRUCT(a STRING)', 'MAP(STRING, STRING)', 'UNION(a STRING, b INT64)',
        ];

        foreach ($types as $type) {
            yield $type => [$type];
        }
    }

    #[DataProvider('columnTypesThatCannotHoldAnEmptyString')]
    public function testAnEmptyStringForAnotherColumnTypeIsRefused(string $type): void
    {
        $this->connection->run("CREATE NODE TABLE Other(id INT64, v {$type}, PRIMARY KEY(id))");
        $this->connection->run('CREATE REL TABLE Linked(FROM Other TO Other, v ' . $type . ')');
        $this->connection->copyInto('Other', [[1, null], [2, null]]);

        $batches = [
            ['Other', [[3, null], [4, '']], null, 'Row 2'],
            ['Other', [['id' => 3, 'v' => $this->stringableReturning('')]], null, 'Row 1'],
            ['Other', [['', 3]], ['v', 'id'], 'Row 1'],
            ['Linked', [[1, 2, '']], null, 'Row 1'],
            ['Linked', [[1, 2, '']], ['v'], 'Row 1'],
        ];
        foreach ($batches as [$table, $rows, $columns, $row]) {
            try {
                $this->connection->copyInto($table, $rows, $columns);
                self::fail('Expected a TypeException.');
            } catch (TypeException $e) {
                self::assertStringContainsString($row, $e->getMessage());
                self::assertStringContainsString('"v"', $e->getMessage());
                self::assertStringContainsString('CREATE', $e->getMessage(), 'the message has to name the way out');
            }
        }

        self::assertSame(2, $this->connection->query('MATCH (o:Other) RETURN count(*)')->fetchOne());
        self::assertSame(0, $this->connection->query('MATCH ()-[l:Linked]->() RETURN count(*)')->fetchOne());
    }

    public function testAnEmptyStringInsideAListOrStructValueIsRefusedLikeTheValueItself(): void
    {
        $this->connection->run('CREATE NODE TABLE Nested(id INT64, l STRING[], s STRUCT(a STRING), PRIMARY KEY(id))');

        foreach ([['l', ['']], ['l', ['a', '']], ['s', ['a' => '']]] as [$column, $value]) {
            try {
                $this->connection->copyInto('Nested', [['id' => 1, $column => $value]]);
                self::fail('Expected a TypeException.');
            } catch (TypeException $e) {
                self::assertStringContainsString('array', $e->getMessage());
            }
        }

        self::assertSame(0, $this->connection->query('MATCH (n:Nested) RETURN count(*)')->fetchOne());
    }

    public function testAnEmptyStringIsStoredInRelationshipProperties(): void
    {
        // The empty string is also a usable primary key, at both ends.
        $this->createPeople();
        $this->connection->copyInto('Bulk', [['', 1], ['Ada', 36]]);
        $this->connection->run('CREATE REL TABLE Says(FROM Bulk TO Bulk, a STRING, n INT64, b STRING)');

        $this->connection->copyInto('Says', [['', 'Ada', '', 1, 'x']]);
        $this->connection->copyInto('says', [['Ada', '', 'x', 2, '']]);
        $this->connection->copyInto('Says', [['', '', '', 3]], ['b', 'n']);

        self::assertSame(
            [['', 'Ada', '', 'x'], ['Ada', '', 'x', ''], ['', '', null, '']],
            array_map(
                array_values(...),
                $this->connection
                    ->query('MATCH (f:Bulk)-[s:Says]->(t:Bulk) RETURN f.name, t.name, s.a, s.b ORDER BY s.n')
                    ->fetchAll(),
            ),
        );
    }

    public function testAnEmptyKeyForANonStringPrimaryKeyFailsTheCopy(): void
    {
        $this->connection->run('CREATE NODE TABLE Num(id INT64, PRIMARY KEY(id))');
        $this->connection->run('CREATE REL TABLE Next(FROM Num TO Num)');
        $this->connection->copyInto('Num', [[0], [1]]);

        foreach ([['', 1], [1, '']] as $row) {
            $thrown = null;
            try {
                $this->connection->copyInto('Next', [$row]);
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(QueryException::class, $thrown);
        }

        self::assertSame(0, $this->connection->query('MATCH ()-[n:Next]->() RETURN count(*)')->fetchOne());
    }

    public function testAnEmptyStringCanBeCopiedInsideATransaction(): void
    {
        $this->connection->run('CREATE NODE TABLE One(s STRING, PRIMARY KEY(s))');

        $this->connection->transaction(static fn(Connection $connection): int => $connection->copyInto('One', [['']]));

        self::assertSame([''], $this->connection->query('MATCH (o:One) RETURN o.s')->fetchColumn('o.s'));
    }

    /**
     * Batches that liblbug would accept in part, or refuse with a text about a temporary file.
     *
     * @return iterable<string, array{string, list<array<array-key, mixed>>, list<string>|null, string}>
     */
    public static function batchesThatDoNotFitTheTable(): iterable
    {
        $case = 'Write column "S" as "s"';

        yield 'letter case, keyed' => ['Fit', [['id' => 'a', 'S' => 'x', 'n' => 1]], null, $case];
        yield 'letter case, columns:' => ['Fit', [['a', 'x', 1]], ['id', 'S', 'n'], $case];
        yield 'letter case beside an empty string' => [
            'Fit', [['id' => 'a', 's' => '', 'N' => 7]], null, 'Write column "N" as "n"',
        ];
        yield 'unknown column, keyed' => ['Fit', [['id' => 'a', 'nope' => 1]], null, 'no column "nope"'];
        yield 'unknown column, columns:' => ['Fit', [['a', 1]], ['id', 'nope'], 'no column "nope"'];
        yield 'extra null' => ['One', [['a', null]], null, 'Row 1 has 2 values'];
        yield 'extra empty string' => ['One', [['a', '']], null, 'Row 1 has 2 values'];
        yield 'extra null beside an empty string' => ['Fit', [['a', '', 7, null]], null, 'Row 1 has 4 values'];
        yield 'too few values' => ['Fit', [['a', 'x']], null, 'Row 1 has 2 values'];
        yield 'two values too many for a node table with columns:' => [
            'Fit', [['a', 'x', null]], ['id'], 'Row 1 has 3 values',
        ];
        yield 'REL without keys' => ['Link', [['']], null, 'Row 1 has 1 values'];
        yield 'REL without keys, columns:' => ['Link', [['']], ['s'], 'Row 1 has 1 values'];
        yield 'bare REL without keys' => ['Bare', [['']], null, 'Row 1 has 1 values'];
        yield 'keyed REL' => ['Link', [['s' => 'x']], null, 'use positional rows'];
        yield 'SERIAL given without columns:' => ['Numbered', [[5, 'x']], null, 'Row 1 has 2 values'];
        yield 'only SERIAL, value without columns:' => ['Counter', [[5]], null, 'Row 1 has 1 values'];
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     * @param list<string>|null             $columns
     */
    #[DataProvider('batchesThatDoNotFitTheTable')]
    public function testABatchThatDoesNotFitTheTableIsRefused(
        string $table,
        array $rows,
        ?array $columns,
        string $message,
    ): void {
        $this->createFitTables();

        try {
            $this->connection->copyInto($table, $rows, $columns);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }

        self::assertSame(0, $this->connection->query('MATCH (n) WHERE label(n) <> "Fit" RETURN count(*)')->fetchOne());
        self::assertSame(0, $this->connection->query('MATCH (n:Fit) RETURN count(*)')->fetchOne());
        self::assertSame(0, $this->connection->query('MATCH ()-[r]->() RETURN count(*)')->fetchOne());
    }

    /** @return iterable<string, array{string, list<array<array-key, mixed>>}> */
    public static function rowsThatAreAnEmptyLine(): iterable
    {
        yield 'single null' => ['One', [[null]]];
        yield 'single null, keyed' => ['One', [['s' => null]]];
        yield 'no value' => ['Counter', [[]]];
    }

    /** @param list<array<array-key, mixed>> $rows */
    #[DataProvider('rowsThatAreAnEmptyLine')]
    public function testARowThatLiblbugWouldSkipIsRefused(string $table, array $rows): void
    {
        $this->createFitTables();

        $this->expectException(TypeException::class);
        $this->expectExceptionMessage('Row 1');

        $this->connection->copyInto($table, $rows);
    }

    public function testASerialColumnNamedInColumnsTakesItsValue(): void
    {
        $this->createFitTables();

        $this->connection->copyInto('Numbered', [['x']]);
        $this->connection->copyInto('Numbered', [[7, 'y']], ['id', 's']);

        self::assertSame(
            ['x', 'y'],
            $this->connection->query('MATCH (n:Numbered) RETURN n.s ORDER BY n.id')->fetchColumn('n.s'),
        );
    }

    public function testAMissingTableKeepsTheDatabaseError(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('nope does not exist');

        $this->connection->copyInto('nope', [['a']]);
    }

    public function testATableCreatedInTheSameTransactionIsChecked(): void
    {
        $this->connection->transaction(static function (Connection $connection): void {
            $connection->run('CREATE NODE TABLE Fresh(s STRING, PRIMARY KEY(s))');

            $thrown = null;
            try {
                $connection->copyInto('Fresh', [['S' => 'a']]);
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            self::assertInstanceOf(InvalidArgumentException::class, $thrown);
            self::assertSame(1, $connection->copyInto('Fresh', [['s' => 'a']]));
        });

        self::assertSame(['a'], $this->connection->query('MATCH (f:Fresh) RETURN f.s')->fetchColumn('f.s'));
    }

    private function createFitTables(): void
    {
        $this->connection->run('CREATE NODE TABLE Fit(id STRING, s STRING, n INT64, PRIMARY KEY(id))');
        $this->connection->run('CREATE NODE TABLE One(s STRING, PRIMARY KEY(s))');
        $this->connection->run('CREATE NODE TABLE Numbered(id SERIAL, s STRING, PRIMARY KEY(id))');
        $this->connection->run('CREATE NODE TABLE Counter(id SERIAL, PRIMARY KEY(id))');
        $this->connection->run('CREATE REL TABLE Link(FROM Fit TO Fit, s STRING)');
        $this->connection->run('CREATE REL TABLE Bare(FROM Fit TO Fit)');
    }

    public function testAStringableIsCopiedAsTheTextItReturns(): void
    {
        // Ordinary Stringables keep working, quoted and escaped exactly as the string they
        // return — only the empty case was ever in question.
        $this->createPeople();

        $copied = $this->connection->copyInto('Bulk', [
            ['name' => $this->stringableReturning('Smith, John'), 'age' => 36],
            ['name' => $this->stringableReturning('say "hi"'), 'age' => 41],
        ]);

        self::assertSame(2, $copied);
        self::assertSame(
            [['b.name' => 'Smith, John', 'b.age' => 36], ['b.name' => 'say "hi"', 'b.age' => 41]],
            $this->connection->query('MATCH (b:Bulk) RETURN b.name, b.age ORDER BY b.age')->fetchAll(),
        );
    }

    /**
     * Text the CSV reader could mistake for something else: whitespace it might trim, a
     * character it might take for the delimiter or the quote, a value that looks like NULL,
     * a list or a quoted field, or a first line that looks like a header.
     *
     * @return iterable<string, array{string}>
     */
    public static function awkwardTexts(): iterable
    {
        $texts = [
            'space' => ' ', 'two spaces' => '  ', 'tab' => "\t", 'form feed' => "\f", 'vertical tab' => "\v",
            'carriage return' => "\r", 'line feed' => "\n", 'CRLF' => "\r\n", 'mixed whitespace' => " \t ",
            'no-break space' => "\u{a0}", 'ideographic space' => "\u{3000}",
            'leading space' => ' a', 'trailing space' => 'a ', 'leading tab' => "\ta", 'trailing tab' => "a\t",
            'leading form feed' => "\fa", 'trailing form feed' => "a\f",
            'leading vertical tab' => "\va", 'trailing vertical tab' => "a\v",
            'leading CR' => "\ra", 'trailing CR' => "a\r", 'leading LF' => "\na", 'trailing LF' => "a\n",
            'inner tab' => "a\tb", 'pipe' => 'a|b', 'semicolon' => 'a;b', 'comma' => 'a,b',
            'list' => '[1,2]', 'struct' => '{a: 1}', 'open bracket' => '[',
            'double quoted' => '"a"', 'padded quoted' => ' "a" ', 'single quoted' => "'a'",
            'two double quotes' => '""', 'two single quotes' => "''", 'one quote' => '"',
            'backslash quote' => 'a\\"b', 'backslash' => '\\', 'NULL word' => 'NULL', '\\N' => '\\N',
            'byte order mark' => "\u{feff}", 'column name' => 's', 'hash' => '#a',
        ];

        foreach ($texts as $name => $text) {
            yield $name => [$text];
        }
    }

    #[DataProvider('awkwardTexts')]
    public function testTextReadsBackUnchanged(string $text): void
    {
        // Both column positions, and both entry points: the reader treated a first and a last
        // field differently, and could drop a whole row without an error.
        $this->connection->run('CREATE NODE TABLE Text(id INT64, s STRING, PRIMARY KEY(id))');

        self::assertSame(1, $this->connection->copyInto('Text', [['id' => 1, 's' => $text]]));
        self::assertSame(1, $this->connection->copyInto('Text', [['s' => $this->stringableReturning($text), 'id' => 2]]));

        self::assertSame(
            [$text, $text],
            $this->connection->query('MATCH (t:Text) RETURN t.s ORDER BY t.id')->fetchColumn('t.s'),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function textsWithANulByte(): iterable
    {
        yield 'alone' => ["\0"];
        yield 'start' => ["\0ab"];
        yield 'middle' => ["a\0b"];
        yield 'end' => ["ab\0"];
    }

    #[DataProvider('textsWithANulByte')]
    public function testTextWithANulByteIsRefused(string $text): void
    {
        // liblbug cuts such a value at the NUL or fails on the file, quoted or not.
        $this->connection->run('CREATE NODE TABLE Text(id INT64, s STRING, PRIMARY KEY(id))');

        foreach ([$text, $this->stringableReturning($text)] as $value) {
            try {
                $this->connection->copyInto('Text', [[1, $value]]);
                self::fail('Expected a TypeException.');
            } catch (TypeException $e) {
                self::assertStringContainsString('NUL byte', $e->getMessage());
            }
        }

        self::assertSame(0, $this->connection->query('MATCH (t:Text) RETURN count(*)')->fetchOne());
    }

    public function testNumbersAndListsGivenAsTextStillLoadTypedColumns(): void
    {
        $this->connection->run('CREATE NODE TABLE Typed(id INT64, l INT64[], d DATE, PRIMARY KEY(id))');

        $this->connection->copyInto('Typed', [['1', '[1,2]', '2020-01-02']]);

        $row = $this->connection->query('MATCH (t:Typed) RETURN t.id, t.l, t.d')->fetchAll()[0];
        self::assertSame(1, $row['t.id']);
        self::assertSame([1, 2], $row['t.l']);
        self::assertSame('2020-01-02', $row['t.d']?->format('Y-m-d'));
    }

    public function testAnUnsupportedValueIsRejectedBeforeTheDatabaseSeesIt(): void
    {
        $this->createPeople();

        $this->expectException(TypeException::class);

        $this->connection->copyInto('Bulk', [['name' => 'Ada', 'age' => [1, 2, 3]]]);
    }

    /** @return iterable<string, array{string}> */
    public static function unusableNames(): iterable
    {
        yield 'injection attempt' => ["Bulk' (name) FROM '/etc/passwd"];
        yield 'quote' => ["Bul'k"];
        yield 'empty' => [''];
    }

    #[DataProvider('unusableNames')]
    public function testAnUnusableTableNameIsRefused(string $table): void
    {
        // The table name goes into the statement as text, so this is the only thing standing
        // between a caller-supplied name and an injected copy statement.
        $this->expectException(InvalidArgumentException::class);

        $this->connection->copyInto($table, [['x']]);
    }

    public function testASemicolonInATableNameDoesNotStartAStatement(): void
    {
        $this->createPeople();
        $this->connection->copyInto('Bulk', [['Ada', 36]]);

        try {
            $this->connection->copyInto('Bulk; MATCH (n) DELETE n', [['x']]);
            self::fail('There is no table of this name.');
        } catch (QueryException $e) {
            self::assertStringContainsString('Bulk; MATCH (n) DELETE n does not exist', $e->getMessage());
        }

        self::assertSame(1, $this->connection->query('MATCH (b:Bulk) RETURN count(b)')->fetchOne());
    }

    public function testAnUnusableColumnNameIsRefused(): void
    {
        $this->createPeople();

        $this->expectException(InvalidArgumentException::class);

        $this->connection->copyInto('Bulk', [['name' => 'Ada']], columns: ['name); MATCH (n) DELETE n; //']);
    }

    public function testNoTemporaryFilesAreLeftBehind(): void
    {
        $this->createPeople();
        // Other processes spool into the same temporary directory, so counting the files there
        // fails at random. Only a file that holds this test's marker is a file of this test.
        $marker = bin2hex(random_bytes(8));

        $this->connection->copyInto('Bulk', [['name' => "good {$marker}", 'age' => 36]]);
        try {
            $this->connection->copyInto('Bulk', [
                ['name' => "first {$marker}", 'age' => 36],
                ['name' => 'Bad', 'age' => new \stdClass()],
            ]);
            self::fail('Expected a TypeException.');
        } catch (TypeException) {
            // The failing path has to clean up too.
        }

        self::assertSame([], $this->copyFilesContaining($marker));
    }

    /** @return list<string> */
    private function copyFilesContaining(string $marker): array
    {
        return array_values(array_filter(
            glob(sys_get_temp_dir() . '/ladybug-copy-*') ?: [],
            // Silenced: another process may delete its file between glob() and the read.
            static fn(string $file): bool => str_contains((string) @file_get_contents($file), $marker),
        ));
    }

    private function stringableReturning(string $text): \Stringable
    {
        return new class ($text) implements \Stringable {
            public function __construct(private readonly string $text) {}

            public function __toString(): string
            {
                return $this->text;
            }
        };
    }

    /** @return iterable<string, array{string}> */
    public static function namesThatNeedQuoting(): iterable
    {
        foreach (
            [
                'Order', 'order', 'My Table', 'a-b', 'a,b', 'a;b', 'a)b', 'a{b', 'a:b', 'a|b',
                'a$b', '%', ' ', '1abc', 'zażółć', '日本',
            ] as $name
        ) {
            yield $name => [$name];
        }
    }

    #[DataProvider('namesThatNeedQuoting')]
    public function testANameThatNeedsQuotingWorksForNodeAndRelTables(string $name): void
    {
        $this->createPeople();
        $this->connection->copyInto('Bulk', [['Ada', 36], ['Alan', 41]]);
        $this->connection->run("CREATE NODE TABLE `{$name}`(id INT64, `{$name}` STRING, PRIMARY KEY(id))");

        self::assertSame(1, $this->connection->copyInto($name, [['id' => 1, $name => 'keyed']]));
        self::assertSame(1, $this->connection->copyInto($name, [[2, 'positional']]));
        self::assertSame(1, $this->connection->copyInto($name, [['columns', 3]], [$name, 'id']));
        self::assertSame(
            ['keyed', 'positional', 'columns'],
            $this->connection->query("MATCH (n:`{$name}`) RETURN n.`{$name}` ORDER BY n.id")->fetchColumn(),
        );

        $this->connection->run("DROP TABLE `{$name}`");
        $this->connection->run("CREATE REL TABLE `{$name}`(FROM Bulk TO Bulk, `{$name}` INT64)");

        self::assertSame(1, $this->connection->copyInto($name, [['Ada', 'Alan', 1]]));
        self::assertSame(1, $this->connection->copyInto($name, [['Alan', 'Ada', 2]], [$name]));
        self::assertSame(
            [1, 2],
            $this->connection->query("MATCH ()-[r:`{$name}`]->() RETURN r.`{$name}` AS v ORDER BY v")->fetchColumn(),
        );
    }

    /** liblbug cannot MATCH a label with a dot in it, so the rows are found by label() or counted. */
    public function testADotInATableName(): void
    {
        $this->createPeople();
        $this->connection->copyInto('Bulk', [['Ada', 36]]);
        $this->connection->run('CREATE NODE TABLE `a.b`(`c.d` STRING, PRIMARY KEY(`c.d`))');

        self::assertSame(1, $this->connection->copyInto('a.b', [['c.d' => 'x']]));
        self::assertSame(['x'], $this->connection->query("MATCH (n) WHERE label(n) = 'a.b' RETURN n.`c.d`")->fetchColumn());

        $this->connection->run('CREATE REL TABLE `e.f`(FROM Bulk TO Bulk, `g.h` INT64)');

        self::assertSame(1, $this->connection->copyInto('e.f', [['Ada', 'Ada', 1]], ['g.h']));
    }

    /** The words that liblbug 0.24.1 refuses as a name without backticks. */
    public function testEveryReservedWordIsAUsableName(): void
    {
        $words = 'ACYCLIC ALL AND ANY ASC ASCENDING CASE CAST COLUMN COMMIT_SKIP_CHECKPOINT CREATE CSR DBTYPE '
            . 'DEFAULT DESC DESCENDING DISTINCT ELSE END ENDS EXISTS FALSE FOR GLOB GROUP HEADERS HINT IN INDEX '
            . 'INSTALL JOIN MACRO MULTI_JOIN NONE NOT NULL ON ONLY OPTIONAL OPTIONS OR ORDER PRIMARY PROFILE '
            . 'ROLLBACK_SKIP_CHECKPOINT SHORTEST SINGLE SORTED STARTS TABLE THEN TRAIL TRUE UNION UNWIND WHEN '
            . 'WHERE WITH WSHORTEST XOR';

        foreach (explode(' ', $words) as $word) {
            $this->connection->run("CREATE NODE TABLE `{$word}`(`{$word}` STRING, PRIMARY KEY(`{$word}`))");

            self::assertSame(1, $this->connection->copyInto($word, [[$word => 'a']]), $word);
            self::assertSame(1, $this->connection->copyInto($word, [['b']], [$word]), $word);
        }
    }

    public function testATableNameIsNotCaseSensitive(): void
    {
        $this->createPeople();

        self::assertSame(1, $this->connection->copyInto('bULK', [['Ada', 36]]));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedNames(): iterable
    {
        yield 'empty' => [''];
        yield 'backtick' => ['Bulk` FROM'];
        yield 'quote' => ["Bulk') RETURN * //"];
        yield 'double quote' => ['a"b'];
        yield 'backslash' => ['a\\b'];
        yield 'final newline' => ["Bulk\n"];
        yield 'tab' => ["a\tb"];
        yield 'C1 control' => ["a\u{85}b"];
        yield 'not UTF-8' => ["a\xff"];
    }

    #[DataProvider('refusedNames')]
    public function testANameThatCouldChangeTheStatementIsRefused(string $name): void
    {
        $this->createPeople();

        foreach ([[$name, null], ['Bulk', [$name]]] as [$table, $columns]) {
            try {
                $this->connection->copyInto($table, [['Ada', 36]], $columns);
                self::fail('The name was accepted.');
            } catch (InvalidArgumentException $e) {
                self::assertStringStartsWith('Not a usable ', $e->getMessage());
            }
        }
    }

    public function testACopyErrorDoesNotShowTheTemporaryFile(): void
    {
        $this->connection->run('CREATE NODE TABLE Numbers(id INT64, PRIMARY KEY(id))');
        $this->connection->run('CREATE REL TABLE Next(FROM Numbers TO Numbers)');

        foreach ([false, true] as $inTransaction) {
            $errors = [];
            $copy = static function (Connection $c) use (&$errors): void {
                try {
                    $c->copyInto('Next', [['', '']]);
                } catch (QueryException $e) {
                    $errors[] = $e;
                }
            };

            try {
                $inTransaction ? $this->connection->transaction($copy) : $copy($this->connection);
            } catch (QueryException $e) {
                $errors[] = $e;
                $errors[] = $e->getPrevious();
            }

            self::assertCount($inTransaction ? 3 : 1, $errors);
            $shown = [];
            foreach ($errors as $error) {
                self::assertInstanceOf(QueryException::class, $error);
                self::assertStringNotContainsString('ladybug-copy-', $error->getMessage() . $error->cypher);
                $shown[] = (string) $error->cypher;
            }
            self::assertStringContainsString("FROM '<copyInto rows>'", $shown[0]);
        }
    }

    /** PHP reads TMPDIR once, so the copy runs in a new process. */
    public function testATemporaryDirectoryWithAQuoteABackslashAndASpace(): void
    {
        $connector = self::connectorUnderTest()->id();
        $directory = \dirname($this->databasePath()) . "/q'uo te\\n";
        self::assertTrue(mkdir($directory));
        $root = \dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . '$database = new Ladybug\Database(":memory:", new Ladybug\Config(connector: '
            . var_export($connector, true) . '));'
            . <<<'PHP'
                $connection = $database->connect();
                $connection->run('CREATE NODE TABLE N(id INT64, PRIMARY KEY(id))');
                echo sys_get_temp_dir(), "\n", $connection->copyInto('N', [[1], [2]]), "\n";
                try {
                    $connection->copyInto('N', [[1]]);
                } catch (Ladybug\Exception\QueryException $e) {
                    echo $e->getMessage(), "\n", $e->cypher;
                }
                $connection->close();
                $database->close();
                PHP;
        // The extension under test is either the one built here or one that php.ini loads.
        $built = $root . '/ext/modules/ladybug.so';
        $load = $connector === 'ext' && is_file($built) ? ['-d', "extension={$built}"] : [];

        $process = proc_open(
            [\PHP_BINARY, ...$load, '-r', $code],
            [1 => ['pipe', 'w']],
            $pipes,
            env_vars: ['TMPDIR' => $directory] + getenv(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process), $output);
        self::assertStringStartsWith("{$directory}\n2\n", $output);
        self::assertStringContainsString("FROM '<copyInto rows>'", $output);
        self::assertStringNotContainsString('ladybug-copy-', $output);
        self::assertSame(1, substr_count($output, 'uo te'), 'only the line of sys_get_temp_dir()');
        self::assertTrue(rmdir($directory));
    }

    /**
     * @return iterable<string, array{list<string>|null}>
     */
    public static function columnLists(): iterable
    {
        yield 'every column' => [null];
        yield 'a column list' => [['w']];
    }

    /**
     * @param list<string>|null $columns
     */
    #[DataProvider('columnLists')]
    public function testACopyGoesIntoTheNamedPairOfARelTable(?array $columns): void
    {
        $this->createPairs();

        self::assertSame(1, $this->connection->copyInto('R', [['a', 'b', 1]], $columns, 'A', 'B'));
        // liblbug ignores the letter case of the pair.
        self::assertSame(1, $this->connection->copyInto('r', [['a', 'c', 2]], $columns, 'a', 'order'));
        self::assertSame(1, $this->connection->copyInto('R', [['c', 'a', 3]], $columns, 'Order', 'My A'));

        $rows = $this->connection->query(
            'MATCH (x)-[r:R]->(y) RETURN label(x), label(y), r.w ORDER BY r.w',
        )->fetchAllNumeric();
        self::assertSame([['A', 'B', 1], ['A', 'Order', 2], ['Order', 'My A', 3]], $rows);
    }

    public function testATableWithOnePairTakesItOrNone(): void
    {
        $this->createPairs();
        $this->connection->run('CREATE REL TABLE One(FROM A TO B)');

        self::assertSame(1, $this->connection->copyInto('One', [['a', 'b']]));
        self::assertSame(1, $this->connection->copyInto('One', [['a', 'b']], from: 'a', to: 'B'));
    }

    /**
     * @return iterable<string, array{string, ?string, ?string, string}>
     */
    public static function wrongPairs(): iterable
    {
        $pairs = ' Pairs: A to B, A to Order, Order to My A.';

        yield 'no pair' => ['R', null, null, 'Table "R" has several FROM/TO pairs. Pass from: and to:.' . $pairs];
        yield 'unknown pair' => ['R', 'B', 'A', 'Table "R" has no pair B to A.' . $pairs];
        yield 'from alone' => ['R', 'A', null, 'Pass both from: and to:, or neither.'];
        yield 'to alone' => ['R', null, 'B', 'Pass both from: and to:, or neither.'];
        yield 'node table' => ['A', 'A', 'B', 'Table "A" is a node table. Do not pass from: and to:.'];
        yield 'quote' => ['R', "A'", 'B', 'Not a usable table name'];
        yield 'empty' => ['R', 'A', '', 'Not a usable table name'];
    }

    #[DataProvider('wrongPairs')]
    public function testAWrongPairIsRefusedAndTheTransactionGoesOn(
        string $table,
        ?string $from,
        ?string $to,
        string $message,
    ): void {
        $this->createPairs();

        $this->connection->transaction(function (Connection $connection) use ($table, $from, $to, $message): void {
            try {
                $connection->copyInto($table, [['a', 'b', 1]], from: $from, to: $to);
                self::fail('The pair was not refused.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }

            $connection->copyInto('R', [['a', 'b', 1]], from: 'A', to: 'B');
        });

        self::assertSame(1, $this->connection->query('MATCH ()-[r:R]->() RETURN count(r)')->fetchOne());
    }

    public function testAWrongKeyInAPairFailsTheTransaction(): void
    {
        $this->createPairs();

        try {
            $this->connection->transaction(function (Connection $connection): void {
                $connection->copyInto('R', [['a', 'b', 1]], from: 'A', to: 'B');
                try {
                    $connection->copyInto('R', [['a', 'nobody', 2]], from: 'A', to: 'B');
                } catch (QueryException) {
                }
            });
            self::fail('The transaction did not fail.');
        } catch (QueryException) {
        }

        self::assertSame(0, $this->connection->query('MATCH ()-[r:R]->() RETURN count(r)')->fetchOne());
    }

    private function createPairs(): void
    {
        foreach (['A', 'B', '`Order`', '`My A`'] as $table) {
            $this->connection->run("CREATE NODE TABLE {$table}(id STRING, PRIMARY KEY(id))");
        }
        $this->connection->run('CREATE REL TABLE R(FROM A TO B, FROM A TO `Order`, FROM `Order` TO `My A`, w INT64)');
        $this->connection->run("CREATE (:A {id: 'a'}), (:B {id: 'b'}), (:`Order` {id: 'c'}), (:`My A` {id: 'a'})");
    }

    private function createPeople(): void
    {
        $this->connection->run('CREATE NODE TABLE Bulk(name STRING, age INT64, PRIMARY KEY(name))');
    }
}
