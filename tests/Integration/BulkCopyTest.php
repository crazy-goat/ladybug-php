<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Exception\InvalidArgumentException;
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
            // @phpstan-ignore argument.type (mixed keys are what this test is about)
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

    public function testAnEmptyStringIsRefusedRatherThanSilentlyStoredAsNull(): void
    {
        // liblbug's CSV reader reads an empty field as NULL and has no sentinel to separate
        // the two, so copying '' would change the value. Refusing says so; storing NULL would
        // not. Documented in the README next to copyInto().
        $this->createPeople();

        try {
            $this->connection->copyInto('Bulk', [['name' => '', 'age' => 1]]);
            self::fail('Expected a TypeException.');
        } catch (TypeException $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString('empty string', $message);
        self::assertStringContainsString('CREATE', $message, 'the message has to name the way out');
    }

    public function testAnEmptyStringableIsRefusedRatherThanSilentlyStoredAsNull(): void
    {
        // A Stringable that stringifies to '' is the value '', so it has to meet the same
        // guard. It used to be written as an empty unquoted field, which liblbug reads back
        // as NULL — on both backends, because the CSV is spooled before either one sees it.
        $this->connection->run('CREATE NODE TABLE Copy(id INT64, s STRING, PRIMARY KEY(id))');

        try {
            $this->connection->copyInto('Copy', [['id' => 1, 's' => $this->stringableReturning('')]]);
            self::fail('Expected a TypeException.');
        } catch (TypeException $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString('empty string', $message);
        self::assertStringContainsString('CREATE', $message, 'the message has to name the way out');
        self::assertSame(
            0,
            $this->connection->query('MATCH (c:Copy) RETURN count(*)')->fetchOne(),
            'a refused row must not land at all',
        );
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
        yield 'space' => ['Bulk table'];
        yield 'leading digit' => ['1Bulk'];
        yield 'empty' => [''];
        yield 'semicolon' => ['Bulk; MATCH (n) DELETE n'];
    }

    #[DataProvider('unusableNames')]
    public function testAnUnusableTableNameIsRefused(string $table): void
    {
        // The table name goes into the statement as text, so this is the only thing standing
        // between a caller-supplied name and an injected copy statement.
        $this->expectException(InvalidArgumentException::class);

        $this->connection->copyInto($table, [['x']]);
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

    private function createPeople(): void
    {
        $this->connection->run('CREATE NODE TABLE Bulk(name STRING, age INT64, PRIMARY KEY(name))');
    }
}
