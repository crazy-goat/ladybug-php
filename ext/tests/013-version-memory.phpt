--TEST--
Reading the liblbug version does not leak the string liblbug allocates for it
--EXTENSIONS--
ladybug
--SKIPIF--
<?php
if (!function_exists('getrusage')) die('skip no getrusage()');
if (getenv('LADYBUG_SANITIZER') !== false) die('skip a sanitizer keeps freed memory');
?>
--FILE--
<?php
// liblbug allocates with malloc, which memory_get_usage() does not see. ru_maxrss is in
// bytes on macOS and in kilobytes elsewhere.
function peak_kb(): int
{
    return intdiv(getrusage()['ru_maxrss'], PHP_OS_FAMILY === 'Darwin' ? 1024 : 1);
}

function read_versions(int $times): void
{
    $extension = new ReflectionExtension('ladybug');
    for ($i = 0; $i < $times; ++$i) {
        ladybug_version();
        if ($i % 5 === 0) {
            ob_start();
            $extension->info();
            ob_end_clean();
        }
    }
}

read_versions(20000);
$before = peak_kb();
read_versions(1000000);
$growth = peak_kb() - $before;

echo $growth < 8 * 1024 ? "no growth\n" : "grew by $growth KB\n";
?>
--EXPECT--
no growth
