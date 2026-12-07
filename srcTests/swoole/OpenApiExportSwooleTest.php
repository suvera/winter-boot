<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use winterBootTests\swoole\support\FixtureServer;

/**
 * Doc 03 §7.3: documents are built in the master after the modules begin,
 * served from every worker, and the headless export produces the same
 * document as the running server.
 */
class OpenApiExportSwooleTest {

    private const APP = 'winterBootTests\\fixtures\\versionapp\\VersionApp';

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    /** @return array{0: int, 1: string} */
    private static function export(string $configDir, string $file, string ...$extra): array {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/openapi-export.php')
            . ' --app ' . escapeshellarg(self::APP) . ' -c ' . escapeshellarg($configDir) . ' -o ' . escapeshellarg($file);
        foreach ($extra as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        exec($cmd . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testCliExportMatchesEndpoint(): void {
        $yaml = <<<YML
    web:
        apiVersion:
            use:
                header: API-Version
            supportedVersions: ["1.0", "2.0"]
    openapi:
        enabled: true
YML;
        $s = (new FixtureServer('', $yaml, 2, self::APP))->start();
        $file = $s->configDir() . '/exported.json';
        try {
            $served = $s->http('GET', '/openapi.json');
            $this->check($served['status'] === 200, 'served: ' . $served['status'] . "\n" . $s->log());
            $this->check(($served['headers']['content-type'] ?? '') === 'application/json', 'content type');
            [$code, $out] = self::export($s->configDir(), $file);
            $this->check($code === 0, 'export: ' . $out);
            $exported = json_decode((string)file_get_contents($file), true);
            $this->check($exported === json_decode($served['body'], true),
                "exported != served\n" . json_encode($exported) . "\n" . $served['body']);
            $this->check(($exported['info']['x-api-version'] ?? null) === '2', 'the highest version first');

            $v1 = $s->http('GET', '/openapi/v1.json');
            [$code, $out] = self::export($s->configDir(), $file, '--document', 'v1');
            $this->check($code === 0, 'export v1: ' . $out);
            $this->check(json_decode((string)file_get_contents($file), true) === json_decode($v1['body'], true), 'v1 differs: ' . $v1['status'] . ' ' . substr($v1['body'], 0, 300) . "\n" . substr((string)file_get_contents($file), 0, 300));

            // Every worker serves the same pre-rendered document.
            $tags = [];
            for ($i = 0; $i < 8; $i++) {
                $tags[$s->http('GET', '/openapi.json')['headers']['etag'] ?? ''] = true;
            }
            $this->check(count($tags) === 1 && !isset($tags['']), 'one ETag across workers: ' . implode(',', array_keys($tags)));
        } finally {
            $s->stop();
        }
    }
}
