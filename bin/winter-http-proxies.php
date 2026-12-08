<?php
declare(strict_types=1);

/**
 * Pre-generates the #[HttpExchange] client proxies of an application, for
 * images that run with winter.http.clients.proxyMode: pregenerated.
 *
 *   php vendor/bin/winter-http-proxies.php --app 'App\MyApplication' -c /app/config -o /app/var/http-proxies
 *
 * Boots the application headless: module begin() does not run, beans stay
 * lazy and nothing connects. -o must be the proxyDir the image runs with.
 */

foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php', __DIR__ . '/../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

use dev\winterframework\web\client\exchange\ProxyPregenerator;

$opts = getopt('c:o:h', ['app:', 'help']);
$app = $opts['app'] ?? '';
$out = $opts['o'] ?? '';
$config = $opts['c'] ?? '';
if (isset($opts['h']) || isset($opts['help']) || !is_string($app) || $app === '' || !is_string($out) || $out === '') {
    fwrite(STDERR, "Usage: winter-http-proxies.php --app <ApplicationClass> -o <absolute proxy dir> [-c <config dir>]\n");
    exit(2);
}
if ($app !== '' && !class_exists($app)) {
    fwrite(STDERR, "Application class not found: $app (is your autoloader set up?)\n");
    exit(2);
}
// The framework reads only -c; this script's own options must not reach it.
$_SERVER['argv'] = is_string($config) && $config !== '' ? [$argv[0], '-c', $config] : [$argv[0]];
try {
    $files = ProxyPregenerator::generate($app, $out);
} catch (Throwable $e) {
    $code = method_exists($e, 'getWinterErrorCode') ? $e->getWinterErrorCode()->value . ' ' : '';
    fwrite(STDERR, 'Failed: ' . $code . $e->getMessage() . "\n");
    exit(1);
}
echo count($files) . ' HTTP client prox' . (count($files) === 1 ? 'y' : 'ies') . ' written to ' . rtrim($out, '/') . "\n";
foreach ($files as $f) {
    echo '  ' . $f . "\n";
}
exit(0);
