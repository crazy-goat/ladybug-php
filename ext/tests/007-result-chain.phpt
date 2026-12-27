--TEST--
A result from ladybug_result_next_set() stays readable after the earlier ones are closed
--EXTENSIONS--
ladybug
--FILE--
<?php
$db = ladybug_database_open('');
$conn = ladybug_connect($db);
$chain = 'RETURN 1; RETURN 2; RETURN 3';

$first = ladybug_query($conn, $chain);
$second = ladybug_result_next_set($first);
ladybug_result_close($first);
var_dump(ladybug_result_fetch($second)[0]);
$third = ladybug_result_next_set($second);
unset($first, $second);
var_dump(ladybug_result_fetch($third)[0]);
var_dump(ladybug_result_next_set($third));
ladybug_result_close($third);

// Only unset, head first, then the database closed under the rest of the chain.
$first = ladybug_query($conn, $chain);
$second = ladybug_result_next_set($first);
unset($first);
var_dump(ladybug_result_column_names($second));
ladybug_database_close($db);
unset($conn, $db);
ladybug_result_close($second);
echo "done\n";
?>
--EXPECT--
int(2)
int(3)
NULL
array(1) {
  [0]=>
  string(1) "2"
}
done
