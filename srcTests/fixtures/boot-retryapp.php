<?php

declare(strict_types=1);

// Boots a retryapp fixture: php boot-retryapp.php <AppClass> -c <configDir>
// Prints "BOOTED <json>" (the PricingService call result, if any) or "BOOTFAIL <json>". Started by RetryFallbackBootTest.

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
$_SERVER['argv'] = [$argv[0], ...array_slice($argv, 2)];
$runner = new class extends dev\winterframework\core\app\WinterWebApplication {
    public static string $result = '';

    protected function serveRequest(): void {
        $cls = 'winterBootTests\\fixtures\\retryapp\\good\\PricingService';
        if ($this->applicationContext->hasBeanByClass($cls)) {
            self::$result = $this->applicationContext->beanByClass($cls)->price('sku-1');
        }
    }
};
try {
    $runner->run($app);
    echo 'BOOTED ' . json_encode(['result' => $runner::$result]) . "\n";
} catch (Throwable $e) {
    $code = method_exists($e, 'getWinterErrorCode') ? $e->getWinterErrorCode()->value : '';
    echo 'BOOTFAIL ' . json_encode(['class' => $e::class, 'message' => $e->getMessage(), 'code' => $code]) . "\n";
}
if (function_exists('posix_kill')) {
    posix_kill(getmypid(), SIGKILL);
}
exit(0);
