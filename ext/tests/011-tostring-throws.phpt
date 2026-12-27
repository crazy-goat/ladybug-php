--TEST--
ladybug_execute() does not run the query when __toString() throws or exits
--EXTENSIONS--
ladybug
--FILE--
<?php
$db = ladybug_database_open('');
$conn = ladybug_connect($db);
ladybug_query($conn, 'CREATE NODE TABLE T(id SERIAL, s STRING, PRIMARY KEY(id))');
$create = ladybug_prepare($conn, 'CREATE (:T {s: $a})');

function rows($conn): int {
    return ladybug_result_fetch(ladybug_query($conn, 'MATCH (t:T) RETURN count(*)'))[0];
}

final class Fails implements Stringable {
    public function __construct(private bool $exit = false) {}
    public function __toString(): string {
        if ($this->exit) {
            exit("exit\n");
        }
        throw new RuntimeException('boom');
    }
}

try {
    ladybug_execute($conn, $create, ['a' => new Fails()]);
} catch (RuntimeException $e) {
    echo get_class($e), ' ', $e->getMessage(), "\n";
}
var_dump(rows($conn));

register_shutdown_function(function () use ($conn): void {
    var_dump(rows($conn));
});
ladybug_execute($conn, $create, ['a' => new Fails(exit: true)]);
?>
--EXPECT--
RuntimeException boom
int(0)
exit
int(0)
