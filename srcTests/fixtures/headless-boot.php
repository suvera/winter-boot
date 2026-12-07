<?php

declare(strict_types=1);

// Boots a fixture app headless and ends normally (no SIGKILL: a headless
// boot must leave nothing running):
//   php headless-boot.php <AppClass> <MainClass> -c <configDir>
// Prints "RESULT <json>" or "BOOTFAIL <json>". Not a test itself.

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

[, $app, $main] = $argv;
$_SERVER['argv'] = [$argv[0], ...array_slice($argv, 3)];
try {
    echo 'RESULT ' . json_encode($main::main($app)) . "\n";
} catch (Throwable $e) {
    $code = method_exists($e, 'getWinterErrorCode') ? $e->getWinterErrorCode()->value : '';
    echo 'BOOTFAIL ' . json_encode(['class' => $e::class, 'message' => $e->getMessage(), 'code' => $code]) . "\n";
}
