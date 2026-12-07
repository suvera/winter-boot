<?php

declare(strict_types=1);

// Runs one WinterTestApplication scenario and ends normally (no SIGKILL: a
// test boot must leave nothing running): php test-boot.php <scenario> [args...]
// Prints "RESULT <json>". Not a test itself.

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
spl_autoload_register(function (string $class) use ($root): void {
    $prefix = 'winterBootTests\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/srcTests/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

echo 'RESULT ' . json_encode([winterBootTests\fixtures\TestBootScenarios::class, $argv[1]]()) . "\n";
