<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/httpclient/GitHubFixtures.php';
require_once __DIR__ . '/fixtures/httpclient/ProxyFixtures.php';

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\web\client\exchange\GeneratedProxy;
use dev\winterframework\web\client\exchange\ProxyFileStore;
use dev\winterframework\web\client\exchange\ProxyGenerator;
use winterBootTests\Fixtures\HttpClient\Proxy\SignatureClient;
use winterBootTests\Support\TestCase;

/** Doc 08 §7.2: generated proxies (no eval) and the private, verified proxy directory. */
final class HttpExchangeProxyGeneratorTest extends TestCase {

    private function tempDir(): string {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/winter-boot-' . posix_geteuid() . '/proxy-test-' . bin2hex(random_bytes(4));
        return $dir;
    }

    private function rmrf(string $dir): void {
        foreach (glob($dir . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) {
            is_dir($f) ? $this->rmrf($f) : @unlink($f);
        }
        @rmdir($dir);
    }

    /** A proxy for a synthetic class name, so each test can load its own copy. */
    private function synthetic(string $marker): GeneratedProxy {
        $cls = 'P' . bin2hex(random_bytes(6));
        $code = "<?php\nnamespace winterBootTests\\Fixtures\\HttpClient\\Gen;\n// header hash 0123\nfinal class $cls { public static function m(): string { return '$marker'; } }\n";
        return new GeneratedProxy('X', 'winterBootTests\\Fixtures\\HttpClient\\Gen\\' . $cls, $cls . '.php', $code);
    }

    public function testGeneratedClassImplementsInterfaceAndCopiesSignatures(): void {
        $p = ProxyGenerator::generate(SignatureClient::class);
        $this->assertTrue(str_contains($p->className, '\\__WinterHttpProxy\\SignatureClient_'), $p->className);
        $this->assertTrue(str_contains($p->code, 'int $limit = \\winterBootTests\\Fixtures\\HttpClient\\Proxy\\SignatureClient::LIMIT'), $p->code);
        $this->assertTrue(str_contains($p->code, '?string $q = NULL'), $p->code);
        $this->assertTrue(str_contains($p->code, 'float $ratio = 1.0'), $p->code);
        $this->assertTrue(str_contains($p->code, 'int $max = \\PHP_INT_MAX'), $p->code);
        $this->assertTrue(str_contains($p->code, '): ?array {'), $p->code);
        $this->assertTrue(str_contains($p->code, "public function nothing(): void {\n        \$this->winterInvoker->invoke('nothing', [], \\func_num_args());"), $p->code);
        $dir = $this->tempDir();
        try {
            $this->assertSame('generated', (new ProxyFileStore($dir))->load($p));
            $this->assertTrue(is_subclass_of($p->className, SignatureClient::class));
            $this->assertSame('loaded', (new ProxyFileStore($dir))->load($p));
            $this->assertSame(0600, fileperms($dir . '/' . $p->fileName) & 0777);
            $this->assertSame(0700, fileperms($dir) & 0777);
        } finally {
            $this->rmrf($dir);
        }
    }

    public function testStringDefaultsWithNewlinesCopiedExactly(): void {
        $p = ProxyGenerator::generate(\winterBootTests\Fixtures\HttpClient\Proxy\NewlineDefaultsClient::class);
        $dir = $this->tempDir();
        try {
            (new ProxyFileStore($dir))->load($p);
            foreach (['note', 'tags'] as $i => $name) {
                $want = (new \ReflectionMethod(\winterBootTests\Fixtures\HttpClient\Proxy\NewlineDefaultsClient::class, 'send'))
                    ->getParameters()[$i]->getDefaultValue();
                $got = (new \ReflectionMethod($p->className, 'send'))->getParameters()[$i]->getDefaultValue();
                $this->assertSame($want, $got, '$' . $name);
            }
        } finally {
            $this->rmrf($dir);
        }
    }

    public function testClassNameChangesWhenInterfaceChanges(): void {
        $dir = $this->tempDir();
        mkdir($dir, 0700, true);
        try {
            $src = "<?php\nnamespace winterBootTests\\Fixtures\\HttpClient\\Changing;\nuse dev\\winterframework\\stereotype\\web\\client\\{HttpExchange, GetExchange};\n"
                . "#[HttpExchange(url: 'http://h.test')]\ninterface C%d {\n    #[GetExchange('%s')]\n    public function get(): array;\n}\n";
            file_put_contents($dir . '/a.php', sprintf($src, 1, '/a'));
            require $dir . '/a.php';
            $a = ProxyGenerator::generate('winterBootTests\\Fixtures\\HttpClient\\Changing\\C1');
            // Same interface name, different file bytes: a second interface name stands in (PHP can't redefine).
            file_put_contents($dir . '/b.php', sprintf($src, 2, '/b'));
            require $dir . '/b.php';
            $b = ProxyGenerator::generate('winterBootTests\\Fixtures\\HttpClient\\Changing\\C2');
            $this->assertTrue($a->className !== $b->className);
            $this->assertSame($a->className, ProxyGenerator::generate('winterBootTests\\Fixtures\\HttpClient\\Changing\\C1')->className);
            $ref = new \ReflectionMethod(ProxyGenerator::class, 'hashInput');
            $in1 = $ref->invoke(null, new \ReflectionClass('winterBootTests\\Fixtures\\HttpClient\\Changing\\C1'));
            file_put_contents($dir . '/a.php', sprintf($src, 1, '/changed'));
            $in2 = $ref->invoke(null, new \ReflectionClass('winterBootTests\\Fixtures\\HttpClient\\Changing\\C1'));
            $this->assertTrue($in1 !== $in2, 'hash input ignores the file bytes');
        } finally {
            $this->rmrf($dir);
        }
    }

    public function testDirOwnershipAndPermissionsFailClosed(): void {
        $dir = $this->tempDir();
        mkdir($dir, 0700, true);
        chmod($dir, 0777);
        try {
            (new ProxyFileStore($dir))->load($this->synthetic('x'));
            throw new \LogicException('world-writable directory accepted');
        } catch (\dev\winterframework\exception\WinterException $e) {
            $this->assertSame('WINTER-HTTPCL-0011', ErrorCodes::codeOf($e));
        } finally {
            $this->rmrf($dir);
        }
        $parent = $this->tempDir();
        mkdir($parent . '/inner', 0700, true);
        chmod($parent, 0777);
        try {
            (new ProxyFileStore($parent . '/inner'))->load($this->synthetic('x'));
            throw new \LogicException('world-writable non-sticky parent accepted');
        } catch (\dev\winterframework\exception\WinterException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'parent'), $e->getMessage());
        } finally {
            chmod($parent, 0700);
            $this->rmrf($parent);
        }
    }

    public function testTamperedBodyWithIntactHeaderNeverLoads(): void {
        foreach ([ProxyFileStore::MODE_AUTO, ProxyFileStore::MODE_ALWAYS, ProxyFileStore::MODE_PREGENERATED] as $mode) {
            $dir = $this->tempDir();
            mkdir($dir, 0700, true);
            try {
                $p = $this->synthetic('genuine');
                $tampered = str_replace("return 'genuine'", "return 'tampered'", $p->code);
                file_put_contents($dir . '/' . $p->fileName, $tampered);
                chmod($dir . '/' . $p->fileName, 0600);
                try {
                    (new ProxyFileStore($dir, $mode))->load($p);
                    $this->assertTrue($mode !== ProxyFileStore::MODE_PREGENERATED, 'pregenerated loaded a different file');
                    $this->assertSame('genuine', ($p->className)::m(), $mode);
                    $this->assertSame($p->code, file_get_contents($dir . '/' . $p->fileName), $mode);
                } catch (\dev\winterframework\exception\WinterException $e) {
                    $this->assertSame(ProxyFileStore::MODE_PREGENERATED, $mode, $mode . ': ' . $e->getMessage());
                    $this->assertSame('WINTER-HTTPCL-0011', ErrorCodes::codeOf($e));
                    $this->assertTrue(str_contains($e->getMessage(), 'differs'), $e->getMessage());
                    $this->assertFalse(class_exists($p->className, false), 'tampered code ran');
                }
            } finally {
                $this->rmrf($dir);
            }
        }
    }

    public function testPregeneratedMissingFileSaysHowToGenerate(): void {
        $dir = $this->tempDir();
        mkdir($dir, 0700, true);
        try {
            (new ProxyFileStore($dir, ProxyFileStore::MODE_PREGENERATED))->load($this->synthetic('x'));
            throw new \LogicException('missing file accepted');
        } catch (\dev\winterframework\exception\WinterException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'proxyMode: auto'), $e->getMessage());
        } finally {
            $this->rmrf($dir);
        }
    }

    public function testAtomicWriteIdenticalBytes(): void {
        $dir = $this->tempDir();
        try {
            $p = $this->synthetic('atomic');
            $store = new ProxyFileStore($dir, ProxyFileStore::MODE_ALWAYS);
            $store->store($p);
            $store->store($p);
            $this->assertSame($p->code, file_get_contents($dir . '/' . $p->fileName));
            $this->assertSame([$p->fileName], array_values(array_diff(scandir($dir), ['.', '..'])), 'temp files left behind');
        } finally {
            $this->rmrf($dir);
        }
    }

    public function testNoEvalInGenerator(): void {
        foreach (glob(dirname(__DIR__) . '/src/web/client/exchange/*.php') as $file) {
            $src = (string)file_get_contents($file);
            $this->assertFalse((bool)preg_match('/\beval\s*\(|exec_inline/', $src), basename($file));
        }
    }
}
