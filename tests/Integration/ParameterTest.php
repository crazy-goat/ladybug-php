<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Database;
use Ladybug\Exception\InvalidArgumentException;
use Ladybug\Exception\QueryException;
use Ladybug\Exception\TypeException;
use Ladybug\PreparedStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(PreparedStatement::class)]
final class ParameterTest extends IntegrationTestCase
{
    /** @return iterable<string, array{0: mixed}> */
    public static function bindableProvider(): iterable
    {
        yield 'int' => [7];
        yield 'int zero' => [0];
        yield 'int negative' => [-7];
        yield 'int max' => [PHP_INT_MAX];
        yield 'float' => [2.5];
        yield 'string' => ['abc'];
        yield 'string empty' => [''];
        yield 'string utf-8' => ['zażółć'];
        yield 'string with quotes' => ["it's \"quoted\""];
        yield 'bool true' => [true];
        yield 'bool false' => [false];
        yield 'null' => [null];
    }

    #[DataProvider('bindableProvider')]
    public function testAValueRoundTripsThroughABinding(mixed $value): void
    {
        self::assertSame($value, $this->connection->query('RETURN $v AS v', ['v' => $value])->fetchOne());
    }

    public function testSeveralParametersInOneQuery(): void
    {
        $row = $this->connection->query(
            'RETURN $i AS i, $f AS f, $s AS s, $b AS b, $n AS n',
            ['i' => 7, 'f' => 2.5, 's' => 'x', 'b' => true, 'n' => null],
        )->fetchRow();

        self::assertSame(['i' => 7, 'f' => 2.5, 's' => 'x', 'b' => true, 'n' => null], $row);
    }

    public function testAParameterIsNotInterpretedAsCypher(): void
    {
        // The whole point of binding: this must come back as text, not run as a query.
        $injection = "'; MATCH (n) DETACH DELETE n; //";

        self::assertSame($injection, $this->connection->query('RETURN $v AS v', ['v' => $injection])->fetchOne());
    }

    public function testDateTimeIsBoundAsATimestamp(): void
    {
        $when = new \DateTimeImmutable('2026-01-02 03:04:05.678901', new \DateTimeZone('UTC'));

        $value = $this->connection->query('RETURN CAST($moment AS TIMESTAMP) AS t', ['moment' => $when])->fetchOne();

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame('2026-01-02 03:04:05.678901', $value->format('Y-m-d H:i:s.u'));
    }

    public function testAStringableIsBoundAsAString(): void
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'from-stringable';
            }
        };

        self::assertSame('from-stringable', $this->connection->query('RETURN $v AS v', ['v' => $stringable])->fetchOne());
    }

    /** @return iterable<string, array{mixed}> */
    public static function referenceProvider(): iterable
    {
        yield from self::bindableProvider();
        yield 'DateTime' => [new \DateTime('2026-01-02 03:04:05', new \DateTimeZone('UTC'))];
        yield 'DateTimeImmutable' => [new \DateTimeImmutable('2026-01-02 03:04:05', new \DateTimeZone('UTC'))];
        yield 'Stringable' => [new class implements \Stringable {
            public function __toString(): string
            {
                return 'from-stringable';
            }
        }];
    }

    /** A reference is what `foreach ($parameters as &$value)` leaves in an array. */
    #[DataProvider('referenceProvider')]
    public function testAReferenceIsBoundLikeItsValueAndStaysUnchanged(mixed $value): void
    {
        $variable = $value;
        $expected = $this->connection->query('RETURN $v AS v', ['v' => $value])->fetchOne();

        $actual = $this->connection->query('RETURN $v AS v', ['v' => &$variable])->fetchOne();

        self::assertEquals($expected, $actual);
        self::assertSame($value, $variable);
    }

    public function testTheResultReportsTheValuesWhichWereSent(): void
    {
        $value = 'sent';
        $result = $this->connection->query('RETURN $v AS v', ['v' => &$value]);
        $value = 'changed later';

        self::assertSame(['v' => 'sent'], $result->parameters);
        self::assertSame('changed later', $value);
    }

    /** One failure is found by the connector at execution, the other while the value is bound. */
    #[DataProvider('failingQueries')]
    public function testAnExceptionReportsTheValuesWhichWereSent(string $cypher, mixed $sent): void
    {
        $value = $sent;
        try {
            $this->connection->query($cypher, ['v' => &$value]);
            self::fail('The query ran.');
        } catch (QueryException $e) {
            $value = 'changed later';

            self::assertSame(['v' => $sent], $e->parameters);
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function failingQueries(): iterable
    {
        yield 'execution' => ['RETURN CAST($v AS INT64)', 'sent'];
        yield 'binding' => ['RETURN $v AS v', [1, 2]];
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function unsupportedReferenceProvider(): iterable
    {
        $open = fopen('php://memory', 'r');
        $closed = fopen('php://memory', 'r');
        \assert($open !== false && $closed !== false);
        fclose($closed);

        yield 'array' => [[1, 2], 'array'];
        yield 'object' => [new \stdClass(), 'stdClass'];
        yield 'open resource' => [$open, 'resource (stream)'];
        yield 'closed resource' => [$closed, 'resource (closed)'];
    }

    #[DataProvider('unsupportedReferenceProvider')]
    public function testAnUnsupportedValueIsNamedByItsType(mixed $value, string $type): void
    {
        $message = "Cannot bind \$v: {$type} is not supported.";

        foreach ([['v' => $value], ['v' => &$value]] as $parameters) {
            try {
                $this->connection->query('RETURN $v AS v', $parameters);
                self::fail('The value was bound.');
            } catch (QueryException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function nulStrings(): iterable
    {
        yield 'string' => ["a\0b"];
        yield 'Stringable' => [new class implements \Stringable {
            public function __toString(): string
            {
                return "a\0b";
            }
        }];
    }

    #[DataProvider('nulStrings')]
    public function testABoundStringWithANulByteIsRefused(mixed $value): void
    {
        $this->expectException(TypeException::class);
        $this->expectExceptionMessage('Cannot bind $v: a string with a NUL byte');

        $this->connection->query('RETURN $v AS v', ['v' => $value]);
    }

    public function testAParameterNameWithANulByteIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('parameter name with a NUL byte');

        $this->connection->query('RETURN $v AS v', ["v\0w" => 1]);
    }

    /** @return iterable<string, array{string}> */
    public static function textEntryPoints(): iterable
    {
        yield 'query' => ['query'];
        yield 'run' => ['run'];
        yield 'queryMultiple' => ['queryMultiple'];
        yield 'prepare' => ['prepare'];
    }

    #[DataProvider('textEntryPoints')]
    public function testQueryTextWithANulByteIsRefused(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('query text with a NUL byte');

        $this->connection->{$method}("RETURN 1\0 AS v");
    }

    public function testADatabasePathWithANulByteIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('database path with a NUL byte');

        new Database($this->databasePath() . "-other\0tail", connector: self::connectorUnderTest());
    }

    public function testACopyNameWithANulByteIsRefused(): void
    {
        foreach ([["Person\0x", null], ['Person', ["name\0x"]]] as [$table, $columns]) {
            try {
                $this->connection->copyInto($table, [['Ada']], $columns);
                self::fail('A name with a NUL byte was accepted.');
            } catch (InvalidArgumentException $e) {
                self::assertStringStartsWith('Not a usable ', $e->getMessage());
            }
        }
    }

    public function testARefusedBindingLeavesTheStatementAsItWas(): void
    {
        $statement = $this->connection->prepare('RETURN $a AS a');
        self::assertSame('x', $statement->execute(['a' => 'x'])->fetchOne());

        try {
            $statement->execute(['a' => 'y', 'b' => "\0"]);
            self::fail('A value with a NUL byte was bound.');
        } catch (TypeException) {
        }

        self::assertSame('z', $statement->execute(['a' => 'z'])->fetchOne());
    }

    public function testAStringableIsConvertedOnce(): void
    {
        $stringable = new class implements \Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                return 'call-' . ++$this->calls;
            }
        };

        $result = $this->connection->query('RETURN $v AS v', ['v' => $stringable]);

        self::assertSame('call-1', $result->fetchOne());
        self::assertSame(1, $stringable->calls);
        self::assertSame(['v' => $stringable], $result->parameters);
    }

    public function testAPreparedStatementIsReusableWithDifferentValues(): void
    {
        $statement = $this->connection->prepare('RETURN $n * 2 AS doubled');

        self::assertSame(4, $statement->execute(['n' => 2])->fetchOne());
        self::assertSame(10, $statement->execute(['n' => 5])->fetchOne());
        self::assertSame(-2, $statement->execute(['n' => -1])->fetchOne());
    }

    /**
     * query() reuses the cached statement, so two independent calls must not share
     * bindings: the second call fails exactly as a freshly prepared statement would.
     */
    public function testACachedQueryDoesNotReuseAnOmittedParameter(): void
    {
        self::assertSame(3, $this->connection->query('RETURN $a + $b AS s', ['a' => 1, 'b' => 2])->fetchOne());

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Parameter b not found.');

        $this->connection->query('RETURN $a + $b AS s', ['a' => 10]);
    }

    public function testAPreparedStatementDoesNotReuseAnOmittedParameter(): void
    {
        $statement = $this->connection->prepare('RETURN $a + $b AS s');
        self::assertSame(3, $statement->execute(['a' => 1, 'b' => 2])->fetchOne());

        try {
            $statement->execute(['a' => 10]);
            self::fail('The omitted parameter b was silently reused.');
        } catch (QueryException $e) {
            self::assertSame('Parameter b not found.', $e->getMessage());
        }

        // The statement stays usable once every parameter is passed again.
        self::assertSame(15, $statement->execute(['a' => 10, 'b' => 5])->fetchOne());
    }

    public function testAnOmittedNullParameterIsNotReused(): void
    {
        $statement = $this->connection->prepare('RETURN $a AS a, $b AS b');
        self::assertSame(['a' => 1, 'b' => null], $statement->execute(['a' => 1, 'b' => null])->fetchAll()[0]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Parameter b not found.');

        $statement->execute(['a' => 2]);
    }

    /** An undeclared name is ignored by liblbug, so omitting it later must still work. */
    public function testOmittingAnUndeclaredParameterLaterStillWorks(): void
    {
        $statement = $this->connection->prepare('RETURN $a AS a');

        self::assertSame(1, $statement->execute(['a' => 1, 'unused' => 2])->fetchOne());
        self::assertSame(5, $statement->execute(['a' => 5])->fetchOne());
    }

    /** Starting over from a fresh handle must not break a result that is still being read. */
    public function testAResultOutlivesTheHandleItCameFrom(): void
    {
        $statement = $this->connection->prepare('UNWIND [1, 2, 3] AS x RETURN x * $a AS v');
        $first = $statement->execute(['a' => 2, 'unused' => 0]);

        self::assertSame(5, $statement->execute(['a' => 5])->fetchOne());
        self::assertSame([2, 4, 6], array_column($first->fetchAll(), 'v'));
    }

    public function testThePreparedStatementCacheReturnsTheSameInstance(): void
    {
        self::assertSame(
            $this->connection->prepare('RETURN $n AS n'),
            $this->connection->prepare('RETURN $n AS n'),
        );
    }

    public function testAnUnsupportedParameterTypeIsRejectedBeforeExecution(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/Cannot bind \$v: stdClass is not supported/');

        $this->connection->query('RETURN $v AS v', ['v' => new \stdClass()]);
    }

    public function testAnArrayParameterIsRejectedWithAdvice(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/Cannot bind \$v/');

        $this->connection->query('RETURN $v AS v', ['v' => [1, 2, 3]]);
    }

    /**
     * liblbug tolerates binding a name the query never mentions, so neither do we turn it
     * into an error — this test pins that behaviour down rather than asserting a throw.
     */
    public function testAnUndeclaredParameterIsIgnored(): void
    {
        self::assertSame(1, $this->connection->query('RETURN 1 AS one', ['unused' => 1])->fetchOne());
    }

    /** $0 and $1 are valid names, although PHP turns the key '1' into the integer 1. */
    public function testAnIntegerKeyBindsTheNumericName(): void
    {
        self::assertSame(5, $this->connection->query('RETURN $0 AS x', [0 => 5])->fetchOne());
        self::assertSame(7, $this->connection->query('RETURN $1 AS x', ['1' => 7])->fetchOne());
        self::assertSame(1, $this->connection->query('RETURN $x AS x', [0 => 5, 'x' => 1])->fetchOne());
        self::assertSame(1, $this->connection->query('RETURN $x AS x', [-1 => 5, 'x' => 1])->fetchOne());
    }

    public function testABindFailureNamesTheIntegerKey(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/Cannot bind \$0: stdClass is not supported/');

        $this->connection->query('RETURN $0 AS x', [0 => new \stdClass()]);
    }

    public function testAReservedWordCannotBeUsedAsAParameterName(): void
    {
        // 'when' collides with the CASE ... WHEN keyword, and the parser rejects it before
        // binding ever happens. Worth documenting: it is a confusing failure otherwise.
        $this->expectException(QueryException::class);

        $this->connection->query('RETURN $when AS v', ['when' => 1]);
    }

    public function testAClosedStatementRefusesToExecute(): void
    {
        $statement = $this->connection->prepare('RETURN $n AS n');
        $statement->close();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/closed/');

        $statement->execute(['n' => 1]);
    }

    public function testASyntaxErrorSurfacesAtPrepareTime(): void
    {
        $this->expectException(QueryException::class);

        $this->connection->prepare('RETURN $n AS'); // trailing AS, no alias
    }
}
