<?php

declare(strict_types=1);

namespace Ladybug\Tests\Integration;

use Ladybug\Connector\Ext\ExtConnector;
use Ladybug\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Close orders that stopped the process with a segmentation fault (#179, #207). Each script runs in
 * a child process, on the connector under test, so both connectors must print the same output.
 */
final class CloseOrderTest extends IntegrationTestCase
{
    /** Results that have no rows of their own, which liblbug cannot destroy after their database. */
    private const HELD = <<<'PHP'
        $held = [
            $connection->query('BEGIN TRANSACTION'),
            $connection->query('CREATE (:T {id: 2})'),
            $connection->query('COMMIT'),
            $connection->prepare('CREATE (:T {id: $id})')->execute(['id' => 3]),
            $statement = $connection->prepare('CREATE (:T {id: $id})'),
            ...$connection->queryMultiple('BEGIN TRANSACTION; CREATE (:T {id: 4}); COMMIT'),
            $connection->query('BEGIN TRANSACTION'),
        ];
        PHP;

    private const REFUSED = <<<'PHP'
        function refused(callable $call): void {
            try {
                $call();
                echo "NOT REFUSED\n";
            } catch (Ladybug\Exception\LadybugException $e) {
                echo $e::class, ': ', $e->getMessage(), "\n";
            }
        }
        PHP;

    /** @return iterable<string, array{0: string, 1: string, 2?: int}> */
    public static function scripts(): iterable
    {
        // Runs for longer than the one second of the alarm.
        $slow = 'UNWIND range(1,3000000) AS i CREATE (:T {id: i})';

        foreach (['database', 'connection'] as $parent) {
            yield "results, then {$parent} closed, then unset" => [
                self::HELD . "\${$parent}->close(); unset(\$held, \$statement); echo 'ok';",
                'ok',
            ];
            yield "results outlive a closed {$parent} until the script ends" => [
                self::HELD . "\${$parent}->close(); echo 'ok';",
                'ok',
            ];
            yield "exit with results of a closed {$parent}" => [
                self::HELD . "\${$parent}->close(); echo 'ok'; exit;",
                'ok',
            ];
        }

        yield 'exit inside an open transaction' => [self::HELD . "echo 'ok'; exit;", 'ok'];

        yield 'fatal error after close' => [
            self::HELD . '$database->close(); echo "ok\n"; eval("function f() {} function f() {}");',
            "ok\n",
            255,
        ];

        yield 'two databases' => [
            self::HELD . <<<'PHP'
                $other = $open();
                $second = $other->connect();
                $kept = $second->query('BEGIN TRANSACTION');
                $database->close();
                echo $second->query('RETURN 1')->fetchOne();
                $other->close();
                PHP,
            '1',
        ];

        foreach (['database, connection, results', 'results, connection, database'] as $order) {
            $items = str_replace(['database', 'connection', 'results'], ['$database', '$connection', '$held'], $order);
            yield "cycle collector: {$order}" => [
                self::HELD . "\$cycle = new stdClass(); \$cycle->items = [{$items}]; \$cycle->self = \$cycle;"
                    . 'unset($cycle, $database, $connection, $held, $statement); gc_collect_cycles(); echo "ok";',
                'ok',
            ];
        }

        yield 'close from a destructor' => [
            self::HELD . <<<'PHP'
                $closer = new class ($database) {
                    public function __construct(private Ladybug\Database $database) {}
                    public function __destruct() { $this->database->close(); }
                };
                unset($closer);
                refused(fn() => $held[0]->count());
                refused(fn() => $statement->execute(['id' => 9]));
                PHP,
            "Ladybug\\Exception\\ConnectionException: This result handle is unusable: its connection was closed.\n"
                . "Ladybug\\Exception\\QueryException: This prepared statement is closed.\n",
        ];

        yield 'database closed while a row is read' => [
            <<<'PHP'
                $connection->run('CREATE (:T {id: 1})');
                $result = $connection->query('MATCH (t:T) RETURN t, t, t.id');
                spl_autoload_register(function () use ($database): void { $database->close(); }, prepend: true);
                echo $result->fetchNumeric()[2], "\n";
                refused(fn() => $result->fetchNumeric());
                PHP,
            "1\nLadybug\\Exception\\ConnectionException: This result handle is unusable: its connection was closed.\n",
        ];

        yield 'fatal error while a row is read' => [
            <<<'PHP'
                $connection->run('CREATE (:T {id: 1})');
                $result = $connection->query('MATCH (t:T) RETURN t');
                register_shutdown_function(function () use ($database, $result): void {
                    $result->close();
                    $database->close();
                    echo "closed\n";
                });
                spl_autoload_register(function (): void { eval('function f() {} function f() {}'); }, prepend: true);
                $result->fetchNumeric();
                PHP,
            "closed\n",
            255,
        ];

        yield 'later results of a chain outlive the first one' => [
            <<<'PHP'
                $raw = $database->connector();
                $db = $raw->openDatabase('', new Ladybug\Config());
                $link = $raw->connect($db);
                $first = $raw->query($link, 'RETURN 1; RETURN 2; RETURN 3');
                $second = $raw->nextResultSet($first);
                $raw->closeResult($first);
                echo $raw->fetch($second)[0];
                $third = $raw->nextResultSet($second);
                $raw->closeResult($second);
                echo $raw->fetch($third)[0];
                $raw->closeResult($third);
                $first = $raw->query($link, 'RETURN 1; RETURN 2');
                $second = $raw->nextResultSet($first);
                $raw->closeResult($first);
                $raw->closeDatabase($db);
                $raw->closeResult($second);
                $database->close();
                PHP,
            '23',
        ];

        // The collector runs when its buffer is full. Each round leaves it one place further from
        // that, so in some round it closes the first result inside its own nextResultSet().
        yield 'collector closes the first result during nextResultSet()' => [
            <<<'PHP'
                ini_set('memory_limit', '512M');
                final class Closer {
                    public ?self $self = null;
                    public static int $inside = 0;
                    public function __construct(private Ladybug\QueryResult $result) { $this->self = $this; }
                    public function __destruct() {
                        self::$inside += in_array('nextResultSet', array_column(debug_backtrace(), 'function'), true) ? 1 : 0;
                        $this->result->close();
                    }
                }
                for ($free = 1; $free <= 12; ++$free) {
                    gc_collect_cycles();
                    $head = $connection->query('RETURN 1; RETURN 2');
                    new Closer($head);
                    $filler = [];
                    while (gc_status()['roots'] < gc_status()['threshold'] - $free) {
                        $item = new stdClass();
                        $filler[] = $item;
                        $copy = $item;
                        unset($copy, $item);
                    }
                    try {
                        $next = $head->nextResultSet();
                    } catch (Ladybug\Exception\LadybugException) {
                        $next = null; // closed before the call could read it
                    }
                    gc_collect_cycles();
                    $connection->query('UNWIND range(1,1000) AS i RETURN i')->fetchAll();
                    if ($next !== null && $next->fetchOne() !== 2) {
                        echo 'wrong row';
                    }
                }
                echo Closer::$inside > 0 ? 'ok' : 'the window was not hit';
                $database->close();
                PHP,
            'ok',
        ];

        // The other database can be opened again at once only if its close was not held back.
        yield 'a fetch suspended in a fiber holds its own database only' => [
            <<<'PHP'
                $connection->run('CREATE (:T {id: 1})');
                $result = $connection->query('MATCH (t:T) RETURN t');
                $fiber = new Fiber(fn() => $result->fetchNumeric());
                $suspend = function (): void {
                    static $suspended = false;
                    if (!$suspended) {
                        $suspended = true;
                        Fiber::suspend();
                    }
                };
                spl_autoload_register($suspend, prepend: true);
                $fiber->start();
                $path = sys_get_temp_dir() . '/ladybug-php-fiber-' . getmypid();
                $config = new Ladybug\Config(connector: $database->connectorId());
                $first = new Ladybug\Database($path, $config);
                $first->close();
                $again = new Ladybug\Database($path, $config);
                echo 'reopened';
                $again->close();
                array_map(unlink(...), glob($path . '*'));
                $fiber->resume();
                $database->close();
                PHP,
            'reopened',
        ];

        foreach ([
            'query()' => "\$connection->query('{$slow}');",
            'execute()' => "\$connection->prepare('{$slow}')->execute();",
            'queryMultiple()' => "\$connection->queryMultiple('{$slow}; RETURN 1');",
        ] as $call => $code) {
            yield "signal handler closes the database during {$call}" => [
                <<<'PHP'
                    pcntl_async_signals(true);
                    pcntl_signal(SIGALRM, function () use ($database): void { $database->close(); echo 'closed'; });
                    pcntl_alarm(1);

                    PHP . "try { {$code} } catch (Ladybug\\Exception\\ConnectionException) {}",
                'closed',
            ];
        }

        yield 'parameter conversion closes the database' => [
            <<<'PHP'
                $statement = $connection->prepare('RETURN $a');
                $value = new class implements Stringable {
                    public static ?Ladybug\Database $database = null;
                    public function __toString(): string { self::$database->close(); return 'text'; }
                };
                $value::$database = $database;
                // The connectors name a different handle first, so only the class is printed.
                try {
                    $statement->execute(['a' => $value]);
                    echo 'NOT REFUSED';
                } catch (Ladybug\Exception\ConnectorException) {
                    echo 'refused';
                }
                PHP,
            'refused',
        ];
    }

    #[DataProvider('scripts')]
    public function testEveryCloseOrderIsSafe(string $script, string $expected, int $exitCode = 0): void
    {
        if (str_contains($script, 'pcntl_') && !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('A signal handler needs ext-pcntl.');
        }

        $connector = self::connectorUnderTest();
        $load = [];
        // The extension under test is either the one built here or one that php.ini loads.
        $built = \dirname(__DIR__, 2) . '/ext/modules/ladybug.so';
        if ($connector instanceof ExtConnector && is_file($built)) {
            $load = ['-d', "extension={$built}"];
        }

        $code = 'require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . self::REFUSED
            . ('$open = fn() => ' . Database::class . '::inMemory(new Ladybug\Config(connector: "') . $connector->id() . '"));'
            . '$database = $open(); $connection = $database->connect();'
            . '$connection->run("CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))");'
            . $script;

        $process = proc_open(
            [PHP_BINARY, ...$load, '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', $code],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame($exitCode, proc_close($process), (string) $output);
        self::assertSame($expected, $output);
    }
}
