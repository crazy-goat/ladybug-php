--TEST--
The database can be closed before its connections, statements and results
--EXTENSIONS--
ladybug
--FILE--
<?php
function writer($db) {
    $conn = ladybug_connect($db);
    ladybug_query($conn, 'BEGIN TRANSACTION');
    ladybug_query($conn, 'CREATE (:T {id: 1})');

    return $conn;
}

function refused(callable $call) {
    try {
        $call();
        echo "NOT REFUSED\n";
    } catch (Ladybug\Ext\Exception $e) {
        echo $e->getCode(), ' ', $e->getMessage(), "\n";
    }
}

$path = __DIR__ . '/006-close-order.db';

// Open write transaction: the close rolls it back and releases the file at once.
$db = ladybug_database_open($path);
$conn = ladybug_connect($db);
ladybug_query($conn, 'CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
$idle = ladybug_connect($db);
$stmt = ladybug_prepare($conn, 'RETURN 1');
$result = ladybug_query($conn, 'UNWIND range(1, 10000) AS i RETURN i');
ladybug_result_fetch($result);
$writer = writer($db);
ladybug_database_close($db);

refused(fn() => ladybug_query($writer, 'RETURN 1'));
refused(fn() => ladybug_result_fetch($result));
refused(fn() => ladybug_execute($idle, $stmt));

$again = ladybug_database_open($path);
$check = ladybug_connect($again);
var_dump(ladybug_result_fetch(ladybug_query($check, 'MATCH (t:T) RETURN count(*)'))[0]);

ladybug_connection_close($writer);
ladybug_connection_close($writer);
ladybug_connection_close($conn);
ladybug_result_close($result);
ladybug_statement_close($stmt);
unset($idle);
refused(fn() => ladybug_query($writer, 'RETURN 1'));

// Handles that are only unset, parent first.
$other = writer($again);
unset($again);
unset($other, $check);
echo "unset\n";

// Connection closed while others stay: the remaining ones are still closed with the database.
$db = ladybug_database_open($path);
[$a, $b, $c] = [ladybug_connect($db), ladybug_connect($db), ladybug_connect($db)];
ladybug_connection_close($b);
unset($a);
ladybug_query($c, 'BEGIN TRANSACTION');
ladybug_database_close($db);
unset($c, $b, $db);

// A parameter conversion that closes a handle must not reach freed memory.
final class Closer implements Stringable {
    public function __construct(private Closure $close) {}
    public function __toString(): string { ($this->close)(); return 'x'; }
}
foreach (['database', 'connection', 'statement'] as $what) {
    $db = ladybug_database_open('');
    $conn = ladybug_connect($db);
    $stmt = ladybug_prepare($conn, 'RETURN $a, $b');
    $closer = new Closer(fn() => match ($what) {
        'database' => ladybug_database_close($db),
        'connection' => ladybug_connection_close($conn),
        'statement' => ladybug_statement_close($stmt),
    });
    refused(fn() => ladybug_execute($conn, $stmt, ['a' => $closer, 'b' => 1]));
}
// The connection passed to ladybug_execute() need not be the one of the statement.
foreach (['database', 'connection'] as $what) {
    $a = ladybug_database_open('');
    $b = ladybug_database_open('');
    $stmt = ladybug_prepare(ladybug_connect($a), 'RETURN $a');
    $other = ladybug_connect($b);
    $closer = new Closer(fn() => $what === 'database'
        ? ladybug_database_close($b)
        : ladybug_connection_close($other));
    refused(fn() => ladybug_execute($other, $stmt, ['a' => $closer]));
}
echo "done\n";
?>
--CLEAN--
<?php
foreach (glob(__DIR__ . '/006-close-order.db*') as $file) {
    unlink($file);
}
?>
--EXPECT--
0 This connection handle is unusable: the database it belongs to was closed.
1 This result handle is unusable: the database it belongs to was closed.
0 This connection handle is unusable: the database it belongs to was closed.
int(0)
0 This connection handle is already closed.
unset
1 This statement handle is unusable: the database it belongs to was closed.
1 This statement handle is unusable: its connection was closed.
0 This statement handle is already closed.
0 This connection handle is unusable: the database it belongs to was closed.
0 This connection handle is already closed.
done
