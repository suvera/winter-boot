<?php
declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\openapi\OpenApiExporter;
use winterBootTests\Support\TestCase;

/** Doc 03 §5.5: bin/winter-openapi.php exports the document with a headless boot. */
class OpenApiExportTest extends TestCase {

    private string $base = '';

    public function __destruct() {
        if ($this->base !== '') {
            exec('rm -rf ' . escapeshellarg($this->base));
        }
    }

    /** @return array{0: int, 1: string} exit code, output */
    private function run(string ...$args): array {
        if ($this->base === '') {
            $this->base = sys_get_temp_dir() . '/winter-boot-' . posix_geteuid() . '/openapi-' . bin2hex(random_bytes(4));
            mkdir($this->base, 0700, true);
        }
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/openapi-export.php');
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        exec($cmd . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testCliExportHeadlessWithoutInfrastructure(): void {
        // eager: true, an unreachable datasource and a module whose begin() throws: none of it may run.
        $this->run('--help');
        $file = $this->base . '/openapi.json';
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp', '-o', $file);
        $this->assertSame(0, $code, $out);
        $doc = json_decode((string)file_get_contents($file), true);
        $this->assertSame('3.1.0', $doc['openapi']);
        $this->assertSame('headlessapp', $doc['info']['title']);
        $this->assertTrue(isset($doc['paths']['/limited']['get']), (string)file_get_contents($file));
        $this->assertTrue(str_contains((string)file_get_contents($file), "\n    \"info\""), 'pretty printed');

        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp', '-o', $this->base . '/o.yaml', '--format', 'yaml');
        $this->assertSame(0, $code, $out);
        $this->assertTrue(str_starts_with((string)file_get_contents($this->base . '/o.yaml'), "openapi: 3.1.0\n"));
    }

    public function testCheckFlagExitsOneOnDrift(): void {
        $this->run('--help');
        $file = $this->base . '/openapi.json';
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp', '-o', $file);
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp', '--check', $file);
        $this->assertSame(0, $code, $out);
        $this->assertTrue(str_contains($out, 'matches'), $out);

        $doc = json_decode((string)file_get_contents($file), true);
        $doc['info']['title'] = 'stale';
        file_put_contents($file, json_encode($doc));
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp', '--check', $file);
        $this->assertSame(1, $code, $out);
        $this->assertTrue(str_contains($out, 'differs from ' . $file . ' at /info/title'), $out);
    }

    public function testUsageAndFailures(): void {
        $this->run('--help');
        [$code] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp');
        $this->assertSame(2, $code, 'neither -o nor --check');
        [$code] = $this->run('--app', 'No\Such\App', '-o', $this->base . '/x.json');
        $this->assertSame(2, $code);
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp', '-o', $this->base . '/x.json', '--document', 'v9');
        $this->assertSame(1, $code, $out);
        $this->assertTrue(str_contains($out, 'WINTER-OPENAPI-0010') && str_contains($out, 'default'), $out);
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\headlessapp\HeadlessApp', '-o', $this->base . '/no/dir/x.json');
        $this->assertSame(1, $code, $out);
        $this->assertTrue(str_contains($out, 'WINTER-OPENAPI-0010'), $out);
    }

    public function testExtensionBeansAreFoundByScanning(): void {
        $this->run('--help');
        $file = $this->base . '/shop.json';
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\openapiapp\good\ShopApp', '-o', $file);
        $this->assertSame(0, $code, $out);
        $doc = json_decode((string)file_get_contents($file), true);
        $this->assertSame(['title' => 'shop', 'version' => '3.0.0', 'description' => 'The shop API'], $doc['info']);
        $this->assertSame('bearer', $doc['components']['securitySchemes']['bearer']['scheme']);
        $this->assertSame([['bearer' => []]], $doc['paths']['/products/{id}']['get']['security']);
        $this->assertSame([], $doc['paths']['/status']['get']['security']);
        $this->assertSame('default', $doc['x-shop'] ?? null);
        $view = $doc['paths']['/products/{id}/view']['get'];
        $this->assertSame(['viewProduct', ['shop']], [$view['operationId'], $view['tags']]);
        $this->assertSame('#/components/schemas/Product', $view['responses']['200']['content']['application/json']['schema']['$ref']);
        $this->assertSame('No such product', $view['responses']['404']['description']);
        $this->assertSame('A product as the API returns it', $doc['components']['schemas']['Product']['description']);
        $this->assertTrue(isset($doc['components']['schemas']['WinterError']), 'the default error provider in a real boot');
        $this->assertFalse(isset($doc['paths']['/openapi.json']), 'enabled: the document routes are not documented');
    }

    public function testBootErrorsCarryTheirCodes(): void {
        $this->run('--help');
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\openapiapp\twoproviders\TwoProvidersApp', '-o', $this->base . '/x.json');
        $this->assertSame(1, $code, $out);
        $this->assertTrue(str_contains($out, 'WINTER-OPENAPI-0007'), $out);
        [$code, $out] = $this->run('--app', 'winterBootTests\fixtures\openapiapp\routeclash\RouteClashApp', '-o', $this->base . '/x.json');
        $this->assertSame(1, $code, $out);
        $this->assertTrue(str_contains($out, 'WINTER-OPENAPI-0009'), $out);
    }

    public function testFirstDifferenceIgnoresKeyOrder(): void {
        $this->assertNull(OpenApiExporter::firstDifference(['a' => 1, 'b' => [1, 2]], ['b' => [1, 2], 'a' => 1]));
        $this->assertSame('/b/1', OpenApiExporter::firstDifference(['b' => [1, 2]], ['b' => [1, 3]]));
        $this->assertSame('/paths/~1x', OpenApiExporter::firstDifference(['paths' => ['/x' => 1]], ['paths' => []]));
    }
}
