<?php

declare(strict_types=1);

// Boots HookApp: php boot-hookapp.php -c <configDir> <requests.json>
// Prints one JSON line "RESULT <json>". Started by ModuleInterceptorOrderTest; not a test itself.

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
require_once $root . '/srcTests/fixtures/hooks/HookFixtures.php';

$spec = array_pop($argv);
$_SERVER['argv'] = $argv;
winterBootTests\fixtures\hookapp\HookRunner::$requests = json_decode((string)file_get_contents($spec), true);
try {
    (new winterBootTests\fixtures\hookapp\HookRunner())->run(winterBootTests\fixtures\hookapp\HookApp::class);
    echo 'RESULT ' . json_encode(winterBootTests\fixtures\hookapp\HookRunner::$results) . "\n";
} catch (Throwable $e) {
    echo 'BOOTFAIL ' . json_encode(['class' => $e::class, 'message' => $e->getMessage()]) . "\n";
}
// Boot leaves an event-loop resource open (CLI boots normally serve forever): end here.
if (function_exists('posix_kill')) {
    posix_kill(getmypid(), SIGKILL);
}
exit(0);
