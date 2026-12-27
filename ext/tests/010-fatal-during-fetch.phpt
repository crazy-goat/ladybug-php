--TEST--
A fatal error in an autoloader during ladybug_result_fetch() leaves the handles closable
--EXTENSIONS--
ladybug
--FILE--
<?php
$db = ladybug_database_open('');
$conn = ladybug_connect($db);
ladybug_query($conn, 'CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
ladybug_query($conn, 'CREATE (:T {id: 1})');
$result = ladybug_query($conn, 'MATCH (t:T) RETURN t');

register_shutdown_function(function () use ($db, $conn, $result): void {
    ladybug_result_close($result);
    ladybug_database_close($db);
    try {
        ladybug_query($conn, 'RETURN 1');
    } catch (Ladybug\Ext\Exception $e) {
        echo $e->getMessage(), "\n";
    }
    echo "closed\n";
});
spl_autoload_register(function (): void {
    function twice() {}
    eval('function twice() {}');
});

ladybug_result_fetch($result);
?>
--EXPECTF--
Fatal error: Cannot redeclare %s
This connection handle is unusable: the database it belongs to was closed.
closed
