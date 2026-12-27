--TEST--
An autoloader that closes the result while ladybug_result_fetch() reads it
--EXTENSIONS--
ladybug
--FILE--
<?php
$db = ladybug_database_open('');
$conn = ladybug_connect($db);
ladybug_query($conn, 'CREATE NODE TABLE T(id INT64, PRIMARY KEY(id))');
ladybug_query($conn, 'CREATE (:T {id: 1})');
$result = ladybug_query($conn, 'MATCH (t:T) RETURN t, t, t.id');

spl_autoload_register(function (string $class) use (&$result): void {
    ladybug_result_close($result);
    [$namespace, $name] = [substr($class, 0, strrpos($class, '\\')), substr(strrchr($class, '\\'), 1)];
    eval("namespace $namespace; class $name { public function __construct(...\$arguments) {} }");
});

$row = ladybug_result_fetch($result);
var_dump(count($row), $row[2]);
try {
    ladybug_result_fetch($result);
} catch (Ladybug\Ext\Exception $e) {
    echo $e->getMessage(), "\n";
}
?>
--EXPECT--
int(3)
int(1)
This result handle is already closed.
