--TEST--
exit and the cycle collector with an open write transaction, parents freed in any order
--EXTENSIONS--
ladybug
--FILE--
<?php
function handles(): stdClass {
    $o = new stdClass();
    $o->db = ladybug_database_open('');
    $o->conn = ladybug_connect($o->db);
    ladybug_query($o->conn, 'CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
    ladybug_query($o->conn, 'BEGIN TRANSACTION');
    ladybug_query($o->conn, 'CREATE (:T {id: 1})');
    $o->stmt = ladybug_prepare($o->conn, 'RETURN 1');
    $o->first = ladybug_query($o->conn, 'RETURN 1; RETURN 2');
    $o->second = ladybug_result_next_set($o->first);
    $o->self = $o;

    return $o;
}

handles();
var_dump(gc_collect_cycles() > 0);

// Results of statements without rows: liblbug must destroy them before the database.
foreach (['BEGIN TRANSACTION', 'CREATE (:T {id: 2})'] as $query) {
    $o = handles();
    if ($query !== 'BEGIN TRANSACTION') {
        ladybug_query($o->conn, 'COMMIT');
    } else {
        ladybug_query($o->conn, 'ROLLBACK');
    }
    $o->write = ladybug_query($o->conn, $query);
    ladybug_database_close($o->db);
    ladybug_result_close($o->write);

    $o = handles();
    ladybug_query($o->conn, 'COMMIT');
    $o->write = ladybug_query($o->conn, $query);
    unset($o);
    gc_collect_cycles();
}
echo "write results\n";

// Request shutdown frees these without regard to who holds whom.
$closed = handles();
ladybug_database_close($closed->db);
$kept = handles();
ladybug_query($kept->conn, 'ROLLBACK');
$kept->begin = ladybug_query($kept->conn, 'BEGIN TRANSACTION');
ladybug_database_close($kept->db);
$left = handles();
ladybug_query($left->conn, 'ROLLBACK');
$left->begin = ladybug_query($left->conn, 'BEGIN TRANSACTION');
echo "exit\n";
exit;
?>
--EXPECT--
bool(true)
write results
exit
