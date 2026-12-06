<?php

declare(strict_types=1);

// Boots a fixture app and dispatches requests in-process:
//   php boot-app.php <AppClass> <requests.json> -c <configDir>
// Prints "RESULT <json>" or "BOOTFAIL <json>" (class, message, code). Not a test itself.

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

$app = $argv[1];
$spec = $argv[2];
$_SERVER['argv'] = [$argv[0], ...array_slice($argv, 3)];
winterBootTests\fixtures\AppRunner::$requests = json_decode((string)file_get_contents($spec), true);
try {
    (new winterBootTests\fixtures\AppRunner())->run($app);
    echo 'RESULT ' . json_encode(winterBootTests\fixtures\AppRunner::$results) . "\n";
} catch (Throwable $e) {
    $code = method_exists($e, 'getWinterErrorCode') ? $e->getWinterErrorCode()->value : '';
    echo 'BOOTFAIL ' . json_encode(['class' => $e::class, 'message' => $e->getMessage(), 'code' => $code]) . "\n";
}
// Boot leaves an event-loop resource open (CLI boots normally serve forever): end here.
if (function_exists('posix_kill')) {
    posix_kill(getmypid(), SIGKILL);
}
exit(0);
