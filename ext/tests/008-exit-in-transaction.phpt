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

// Request shutdown frees these without regard to who holds whom.
$closed = handles();
ladybug_database_close($closed->db);
$kept = handles();
echo "exit\n";
exit;
?>
--EXPECT--
bool(true)
exit
