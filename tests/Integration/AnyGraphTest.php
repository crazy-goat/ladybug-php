<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Type\Rel;

/**
 * In an `ANY` graph liblbug gives the label of a node as a list. The graph is in a file database:
 * in memory, `CREATE GRAPH` writes a file into the current directory.
 */
final class AnyGraphTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->connection->run('CREATE GRAPH g ANY');
        $this->connection->run('USE GRAPH g');

        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();

        parent::tearDown();
    }

    public function testANodeHasItsFirstLabel(): void
    {
        $this->connection->run('CREATE (:A {name: "one"}), (:B:C:D {name: "several"}), ({name: "none"}), (:`a:b,c` {name: "quoted"})');

        $rows = $this->connection->query('MATCH (n) RETURN n, label(n) AS first ORDER BY n.id')->fetchAll();

        self::assertSame(['A', 'B', '_nodes', 'a:b,c'], array_map(static fn(array $row): string => $row['n']->label, $rows));
        self::assertSame(['A', 'B', '_nodes', 'a:b,c'], array_column($rows, 'first'));
        self::assertSame('{"name":"one"}', $rows[0]['n']->properties['data']);
    }

    public function testAnEmptyLabelListAndANullLabelGiveAnEmptyLabel(): void
    {
        $this->connection->run('CREATE (:Empty), (:NullFirst), (:NullList)');
        $this->connection->run('MATCH (n:Empty) SET n.label = []');
        $this->connection->run('MATCH (n:NullFirst) SET n.label = [NULL, "Q"]');
        $this->connection->run('MATCH (n:NullList) SET n.label = NULL');

        $rows = $this->connection->query('MATCH (n) RETURN n')->fetchAll();

        self::assertSame(['', '', ''], array_map(static fn(array $row): string => $row['n']->label, $rows));
    }

    public function testNodesInAListAndInAPathHaveTheirFirstLabel(): void
    {
        $this->connection->run('CREATE (:A:X)-[:K]->(:B)-[:L]->()');

        $list = $this->connection->query('MATCH (n:A) RETURN [n] AS l')->fetchAll()[0]['l'];
        $path = $this->connection->query('MATCH p = (:A)-[]->()-[]->() RETURN p')->fetchAll()[0]['p'];

        self::assertSame('A', $list[0]->label);
        self::assertSame(['A', 'B', '_nodes'], array_column($path->nodes, 'label'));
        self::assertSame(['K', 'L'], array_column($path->rels, 'label'));
    }

    /** The README describes these values of liblbug, so a change of them must be seen. */
    public function testAVariableLengthPathMovesSomeLabelsToTheProperties(): void
    {
        $this->connection->run('CREATE (:A)-[:K]->(:B:Y)-[:L]->(:C)');

        $path = $this->connection->query('MATCH p = (:A)-[*2..2]->() RETURN p')->fetchAll()[0]['p'];

        self::assertSame(['A', '_nodes', 'C'], array_column($path->nodes, 'label'));
        self::assertSame(['B', 'Y'], $path->nodes[1]->properties['label']);
        self::assertSame(['_edges', '_edges'], array_column($path->rels, 'label'));
        self::assertSame(['K', 'L'], array_map(static fn(Rel $rel): mixed => $rel->properties['label'], $path->rels));
    }

    public function testTheLabelIsTheSameAfterTheDatabaseIsReopened(): void
    {
        $this->connection->run('CREATE (:A:B)');
        $this->database->close();

        $this->database = $this->reopen();
        $this->connection = $this->database->connect();
        $this->connection->run('USE GRAPH g');

        self::assertSame('A', $this->connection->query('MATCH (n) RETURN n')->fetchAll()[0]['n']->label);
    }
}
