--TEST--
ladybug_database_open() refuses a negative number for a size or count
--EXTENSIONS--
ladybug
--FILE--
<?php
function open(array $config): void
{
    try {
        ladybug_database_close(ladybug_database_open('', $config));
        echo "opened\n";
    } catch (Ladybug\Ext\Exception $e) {
        echo $e->getMessage(), "\n";
    }
}

foreach (['bufferPoolSize', 'maxThreads', 'maxDbSize', 'checkpointThreshold'] as $key) {
    open([$key => -1]);
}

// The check reads the number that the value converts to, also behind a reference.
$value = -2;
open(['maxThreads' => &$value]);
open(['maxThreads' => '-3']);
open(['maxThreads' => -4.5]);

// A float is checked before the conversion, which can wrap it to a positive number.
foreach (['bufferPoolSize', 'maxThreads', 'maxDbSize', 'checkpointThreshold'] as $key) {
    open([$key => -1e19]);
}
$value = -1e30;
open(['maxThreads' => &$value]);
open(['maxThreads' => -INF]);
open(['maxThreads' => '-1e30']);

// These convert to 0 or 1, which is not negative.
open(['maxThreads' => null]);
open(['maxThreads' => 'text']);
open(['maxThreads' => -0.5]);
open(['checkpointThreshold' => 0]);
?>
--EXPECTF--
The config value "bufferPoolSize" cannot be negative, got -1.
The config value "maxThreads" cannot be negative, got -1.
The config value "maxDbSize" cannot be negative, got -1.
The config value "checkpointThreshold" cannot be negative, got -1.
The config value "maxThreads" cannot be negative, got -2.
The config value "maxThreads" cannot be negative, got -3.
The config value "maxThreads" cannot be negative, got -4.5.
The config value "bufferPoolSize" cannot be negative, got -1.0e+19.
The config value "maxThreads" cannot be negative, got -1.0e+19.
The config value "maxDbSize" cannot be negative, got -1.0e+19.
The config value "checkpointThreshold" cannot be negative, got -1.0e+19.
The config value "maxThreads" cannot be negative, got -1.0e+30.
The config value "maxThreads" cannot be negative, got %s.
The config value "maxThreads" cannot be negative, got %i.
opened
opened
opened
opened
