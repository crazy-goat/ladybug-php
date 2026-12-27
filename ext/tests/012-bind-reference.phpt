--TEST--
The raw extension binds a referenced value, and names an unsupported one like get_debug_type()
--EXTENSIONS--
ladybug
--FILE--
<?php
$db = ladybug_database_open('', []);
$conn = ladybug_connect($db);
$statement = ladybug_prepare($conn, 'RETURN $v AS v');

$stringable = new class {
    public function __toString(): string
    {
        return 'text';
    }
};

foreach ([null, true, false, 7, 2.5, 'abc', new DateTime('2026-01-02 03:04:05 UTC'), $stringable] as $value) {
    $variable = $value;
    $result = ladybug_execute($conn, $statement, ['v' => &$variable]);
    ladybug_result_fetch($result);
    ladybug_result_close($result);
    var_dump($variable === $value);
}

$closed = fopen('php://memory', 'r');
fclose($closed);

foreach ([[1], new stdClass(), STDOUT, $closed] as $value) {
    try {
        ladybug_execute($conn, $statement, ['v' => &$value]);
    } catch (Ladybug\Ext\QueryError $e) {
        echo strstr($e->getMessage(), ' is not', true), "\n";
    }
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
Cannot bind $v: array
Cannot bind $v: stdClass
Cannot bind $v: resource (stream)
Cannot bind $v: resource (closed)
