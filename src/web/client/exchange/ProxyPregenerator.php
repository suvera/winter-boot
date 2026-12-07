<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\core\app\WinterHeadlessWebApplication;
use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\exception\WinterException;

/**
 * 2.4+: writes every #[HttpExchange] proxy of an application into a
 * directory, for images that run with proxyMode: pregenerated
 * (bin/winter-http-proxies.php). Boots the application headless, so no
 * module begins and nothing connects.
 */
final class ProxyPregenerator {
    private function __construct() {
    }

    /**
     * @param class-string $appClass the #[WinterBootApplication] starter
     * @param string $outDir absolute directory; the image's winter.http.clients.proxyDir
     * @return list<string> the proxy file names written
     */
    public static function generate(string $appClass, string $outDir): array {
        $outDir = rtrim($outDir, '/');
        if ($outDir === '' || $outDir[0] !== '/') {
            throw new WinterException('The proxy output directory must be an absolute path')
                ->withWinterErrorCode(HttpClError::PROXY_FILE_INVALID);
        }
        // Created here, 0755 down the whole path, so the runtime user of the
        // image can reach it (the store itself would create it 0700).
        if (!is_dir($outDir)) {
            $old = umask(0022);
            try {
                @mkdir($outDir, 0755, true);
            } finally {
                umask($old);
            }
        }
        $boot = new WinterHeadlessWebApplication([
            HttpClientGroupRegistry::PREFIX . 'proxyMode' => ProxyFileStore::MODE_ALWAYS,
            HttpClientGroupRegistry::PREFIX . 'proxyDir' => $outDir,
        ]);
        $boot->run($appClass);
        $ctx = $boot->getApplicationContext();
        if (!$ctx->hasBeanByClass(HttpClientGroupRegistry::class)) {
            return [];
        }
        $files = [];
        foreach ($ctx->beanByClass(HttpClientGroupRegistry::class)->getProxyFiles() as $file) {
            // Readable by the runtime user, writable by none of them: generated
            // code holds no secret, and every file is still compared byte for
            // byte with freshly generated code before it is loaded.
            if (!@chmod($outDir . '/' . $file, 0644)) {
                throw new WinterException('Cannot make HTTP client proxy ' . $file . ' readable')
                    ->withWinterErrorCode(HttpClError::PROXY_FILE_INVALID);
            }
            $files[] = $file;
        }
        if (!@chmod($outDir, 0755)) {
            throw new WinterException('Cannot make HTTP client proxy directory ' . $outDir . ' readable')
                ->withWinterErrorCode(HttpClError::PROXY_FILE_INVALID);
        }
        return $files;
    }
}
