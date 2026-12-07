<?php
declare(strict_types=1);

/**
 * Exports the application's OpenAPI 3.1 document (2.4+).
 *
 *   php vendor/bin/winter-openapi.php --app 'App\MyApplication' -c config -o build/openapi.json
 *   php vendor/bin/winter-openapi.php --app 'App\MyApplication' -c config --check build/openapi.json
 *
 * Boots the application headless: module begin() does not run, beans stay
 * lazy and nothing connects, so it runs in an image build or CI without a
 * database. The profile is the starter's own. Exit codes: 0 done (or no
 * drift), 1 drift or failure, 2 usage.
 */

foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php', __DIR__ . '/../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

use dev\winterframework\openapi\OpenApiExporter;

$opts = getopt('c:o:f:h', ['app:', 'format:', 'document:', 'check:', 'help']);
$app = $opts['app'] ?? '';
$out = $opts['o'] ?? '';
$check = $opts['check'] ?? '';
$config = $opts['c'] ?? '';
$format = $opts['format'] ?? $opts['f'] ?? 'json';
$document = $opts['document'] ?? null;
if (isset($opts['h']) || isset($opts['help']) || !is_string($app) || $app === '' || !is_string($out) || !is_string($check)
    || ($out === '' && $check === '') || !is_string($format) || ($document !== null && !is_string($document))) {
    fwrite(STDERR, "Usage: winter-openapi.php --app <ApplicationClass> [-c <config dir>] (-o <file> | --check <file>)\n"
        . "                          [--format json|yaml] [--document <name>]\n");
    exit(2);
}
if (!class_exists($app)) {
    fwrite(STDERR, "Application class not found: $app (is your autoloader set up?)\n");
    exit(2);
}
// The framework reads only -c; this script's own options must not reach it.
$_SERVER['argv'] = is_string($config) && $config !== '' ? [$argv[0], '-c', $config] : [$argv[0]];
try {
    $result = OpenApiExporter::export($app, $format, $document);
    if ($check !== '') {
        $diff = OpenApiExporter::firstDifference(
            OpenApiExporter::readDocument($check),
            json_decode(json_encode($result['document']), true)
        );
        if ($diff !== null) {
            fwrite(STDERR, 'OpenAPI document "' . $result['name'] . '" differs from ' . $check . ' at ' . $diff . "\n");
            exit(1);
        }
        echo 'OpenAPI document "' . $result['name'] . '" matches ' . $check . "\n";
    }
    if ($out !== '') {
        OpenApiExporter::write($out, $result['body']);
        echo 'OpenAPI document "' . $result['name'] . '" written to ' . $out . "\n";
    }
} catch (Throwable $e) {
    $code = method_exists($e, 'getWinterErrorCode') ? $e->getWinterErrorCode()->value . ' ' : '';
    fwrite(STDERR, 'Failed: ' . $code . $e->getMessage() . "\n");
    exit(1);
}
exit(0);
