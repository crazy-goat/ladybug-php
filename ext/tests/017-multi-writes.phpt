--TEST--
ladybug_database_open() with enableMultiWrites false refuses a second write transaction
--EXTENSIONS--
ladybug
--FILE--
<?php
$db = ladybug_database_open('', ['enableMultiWrites' => false]);
$first = ladybug_connect($db);
$second = ladybug_connect($db);
ladybug_query($first, 'CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
ladybug_query($first, 'BEGIN TRANSACTION');
ladybug_query($first, 'CREATE (:T {id: 1})');
try {
    ladybug_query($second, 'CREATE (:T {id: 1})');
    echo "NOT REFUSED\n";
} catch (Ladybug\Ext\QueryError $e) {
    echo $e->getMessage(), "\n";
}
ladybug_query($first, 'COMMIT');
var_dump(ladybug_result_fetch(ladybug_query($second, 'MATCH (t:T) RETURN count(*)'))[0]);
ladybug_database_close($db);
?>
--EXPECTF--
%AOnly one write transaction at a time%A
int(1)
