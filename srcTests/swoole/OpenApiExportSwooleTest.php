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

    /**
     * Under a context path the endpoints answer below it, versioning on and
     * off, and a fully booted app with OpenAPI attributes on its classes
     * starts (a class-level #[Schema] DTO is not a bean).
     */
    public function testContextPathAndAttributesInRealBoot(): void {
        $s = (new FixtureServer('', "    openapi:\n        enabled: true\n        description: The shop API\n", 1,
            'winterBootTests\\fixtures\\openapiapp\\good\\ShopApp', '/api'))->start();
        try {
            $r = $s->http('GET', '/api/openapi.json');
            $this->check($r['status'] === 200, 'shop: ' . $r['status'] . "\n" . $s->log());
            $doc = json_decode($r['body'], true);
            $this->check(($doc['servers'][0]['url'] ?? null) === '/api', 'servers: ' . json_encode($doc['servers'] ?? null));
            $this->check(isset($doc['paths']['/products/{id}/view']['get']['responses']['404']), 'attributes read');
            $this->check($s->http('GET', '/api/openapi.yaml')['status'] === 200, 'yaml under the context path');
            $cat = $s->http('GET', '/api/catalog');
            $this->check($cat['body'] === 'catalog', '#[Schema] on a component stays a bean: ' . $cat['status'] . ' ' . $cat['body'] . "\n" . substr($s->log(), -3000));
            $dto = $s->http('GET', '/api/products/7/view');
            $this->check(json_decode($dto['body'], true) === ['id' => 7, 'name' => 'p7'], 'the DTO route works: ' . $dto['status'] . ' ' . $dto['body']);
        } finally {
            $s->stop();
        }
        $yaml = <<<YML
    web:
        apiVersion:
            use:
                header: API-Version
            supportedVersions: ["1.0", "2.0"]
    openapi:
        enabled: true
YML;
        $s = (new FixtureServer('', $yaml, 1, self::APP, '/api'))->start();
        try {
            foreach (['/api/openapi.json', '/api/openapi/v1.json', '/api/openapi/v2.yaml'] as $path) {
                $r = $s->http('GET', $path);
                $this->check($r['status'] === 200, $path . ': ' . $r['status'] . "\n" . $s->log());
            }
        } finally {
            $s->stop();
        }
    }
}
