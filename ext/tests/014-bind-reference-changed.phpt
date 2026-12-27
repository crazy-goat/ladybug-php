--TEST--
ladybug_execute() holds a referenced value which format() or a destructor changes
--EXTENSIONS--
ladybug
--FILE--
<?php
class Replacing extends DateTime
{
    public string $text = 'alive';

    public function format(string $format): string
    {
        global $held;
        $held = 1;
        $junk = new stdClass();
        $junk->a = str_repeat('j', 200);

        return $this->text;
    }
}

class Closing extends DateTime
{
    public function format(string $format): string
    {
        global $held;
        $held = 1;

        return 'text';
    }

    public function __destruct()
    {
        ladybug_statement_close($GLOBALS['statement']);
    }
}

$db = ladybug_database_open('', []);
$conn = ladybug_connect($db);
$statement = ladybug_prepare($conn, 'RETURN $v AS v');

$held = new Replacing();
$result = ladybug_execute($conn, $statement, ['v' => &$held]);
var_dump(ladybug_result_fetch($result), $held);
ladybug_result_close($result);

// The last holder of the object is the extension: its destructor runs after the binding.
$held = new Closing();
try {
    ladybug_execute($conn, $statement, ['v' => &$held]);
} catch (Ladybug\Ext\Exception $e) {
    echo $e->getMessage(), "\n";
}
?>
--EXPECT--
array(1) {
  [0]=>
  string(5) "alive"
}
int(1)
This statement handle is already closed.
