--TEST--
phpinfo() prints the ABI version that ladybug_abi_version() returns
--EXTENSIONS--
ladybug
--FILE--
<?php
ob_start();
phpinfo(INFO_MODULES);
preg_match('/^ABI version => (.*)$/m', ob_get_clean(), $line);

var_dump($line[1] === (string) ladybug_abi_version());
?>
--EXPECT--
bool(true)
