<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\exception\code\TestError;
use dev\winterframework\test\error\ErrorCodeAssert;
use winterBootTests\Support\AppBoot;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/**
 * Doc 09 (reduced scope): WinterTestApplication with #[TestBean] and
 * boot(beans:), the test-doubles gate, and the headless-boot contract.
 * Each boot runs in its own process, which must end on its own (exit 0).
 */
final class WinterTestApplicationTest extends TestCase {
    private const TEST_APP = 'winterBootTests\\fixtures\\testbeanapp\\TestBeanApp';
    private const HEADLESS_APP = 'winterBootTests\\fixtures\\headlessapp\\HeadlessApp';
    private const HEADLESS_MAIN = 'winterBootTests\\fixtures\\headlessapp\\HeadlessMain';

    /** @return array<string, mixed> the RESULT payload; fails unless the process exited 0 within 60 s */
    private static function php(string $script, array $args): array {
        $cmd = [PHP_BINARY, dirname(__FILE__) . '/fixtures/' . $script, ...$args];
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = microtime(true) + 60;
        do {
            $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if ($status['running']) {
            proc_terminate($proc, 9);
            proc_close($proc);
            throw new AssertionFailed('the boot left the process running: ' . substr($out, -2000));
        }
        proc_close($proc);
        if ($status['exitcode'] !== 0 || preg_match('/^(RESULT|BOOTFAIL) (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('exit ' . $status['exitcode'] . ': ' . substr($out, -2000));
        }
        return json_decode($m[2], true) + ['_kind' => $m[1]];
    }

    private static function scenario(string $name): array {
        return self::php('test-boot.php', [$name]);
    }

    public function testTestBeanAndBeansOverridesReplaceBeforeEagerBeans(): void {
        $r = self::scenario('replace');
        $this->assertSame(1, $r['checkoutBuiltEagerly'], 'eager: true builds the service once, after the overrides');
        $this->assertTrue($r['gatewayIsFake']);
        $this->assertSame('fake:5', $r['charge']);
        $this->assertTrue($r['fakeAutowired'], 'a #[TestBean] is built by the container');
        $this->assertSame(42, $r['clientByType'], 'an #[HttpExchange] client replaced by type');
        $this->assertTrue($r['clientByName'], '... and by its bean name, without needing its group');
        $this->assertTrue($r['greeterByType'], 'boot(beans:) by type');
        $this->assertTrue($r['greeterByName'], 'the replaced bean name follows the type');
        $this->assertTrue($r['mailerByName'], 'boot(beans:) by bean name');
        $this->assertTrue($r['testBeanName'], '#[TestBean(name:)]');
        $this->assertSame(0, $r['realGatewayBuilt'], 'eager loading never builds the replaced real bean');
        $this->assertSame([1, 0], [$r['chargesBeforeReset'], $r['chargesAfterReset']], 'resetTestBeans()');
    }

    public function testFullBootSequenceWithoutServer(): void {
        $r = self::scenario('replace');
        $this->assertTrue($r['moduleBegun'], 'modules are begun as in production');
        $this->assertTrue($r['readyRan'], '#[OnApplicationReady] runs');
        $this->assertSame('on', $r['property'], 'boot(properties:) on the real property context');
        $this->assertTrue($r['argvRestored']);
    }

    public function testOneContextPerProcess(): void {
        $r = self::scenario('replace');
        $this->assertTrue($r['sameContext'], 'same arguments: the same context');
        $this->assertTrue($r['current']);
        $this->assertSame('WINTER-TEST-0003', $r['otherArgs']['code'] ?? null, json_encode($r['otherArgs']));
        $this->assertSame('WINTER-TEST-0012', self::scenario('notBooted')['code']);
    }

    public function testBootErrorRememberedAndRethrown(): void {
        $r = self::scenario('failureRemembered');
        $this->assertSame('WINTER-TEST-0006', $r['first']['code'] ?? null, json_encode($r));
        $this->assertTrue($r['same'], 'the same exception object on the second call');
        $this->assertTrue($r['otherArgsSame'], 'also for other arguments');
        $this->assertTrue($r['currentSame'], 'and from current()');
        $this->assertFalse(str_contains($r['first']['message'], 'stdClass Object'), 'never the object state');
    }

    public function testOverrideRefusals(): void {
        $this->assertSame('WINTER-TEST-0005', self::scenario('coreBean')['code']);
        $r = self::scenario('twoDoubles');
        $this->assertSame('WINTER-TEST-0006', $r['code']);
        $this->assertTrue(str_contains($r['message'], 'Two test doubles'), $r['message']);
        $r = self::scenario('moduleHoldsReplaced');
        $this->assertSame('WINTER-TEST-0007', $r['code'], json_encode($r));
    }

    public function testTestBeanOutsideTestBootStopsStartup(): void {
        $f = AppBoot::failure(self::TEST_APP, '');
        $this->assertSame('WINTER-TEST-0008', $f['code'], json_encode($f));
        $this->assertTrue(str_contains($f['message'], 'FakePaymentGateway') || str_contains($f['message'], 'FakeQuoteClient'),
            $f['message']);
        $r = self::php('headless-boot.php', [self::TEST_APP, self::HEADLESS_MAIN]);
        $this->assertSame('BOOTFAIL', $r['_kind']);
        $this->assertSame('WINTER-TEST-0008', $r['code'], 'a headless boot keeps the gate closed too');
        $r = self::php('headless-boot.php', [self::HEADLESS_APP, 'winterBootTests\\fixtures\\headlessapp\\GateClosedMain']);
        $this->assertSame('WINTER-TEST-0008', $r['code'] ?? null, 'bean overrides with the gate closed: ' . json_encode($r));
    }

    public function testHeadlessBootSkipsBeginEagerAndConnections(): void {
        $r = self::php('headless-boot.php', [self::HEADLESS_APP, self::HEADLESS_MAIN]);
        $this->assertSame('RESULT', $r['_kind'], json_encode($r));
        $this->assertSame(0, $r['eagerBuilt'], 'eager: true is ignored');
        $this->assertSame(1, $r['probeAfterLookup'], 'beans are built when the tool asks');
        $this->assertTrue($r['throwingInit'], 'module init() runs');
        $this->assertTrue($r['safeBegun'], 'a HeadlessSafeModule is begun');
        $this->assertFalse($r['ready'], 'no #[OnApplicationReady]');
        $this->assertTrue($r['route'], 'routes are built');
    }

    public function testSameAppFailsANormalBoot(): void {
        // Proves the headless test exercises real differences: each step it skips stops a normal boot.
        $store = "    resilience:\n        ratelimit:\n            store: local\n";
        $group = "    http:\n        clients:\n            groups:\n                nowhere:\n                    baseUrl: http://n.test\n";
        $module = "modules:\n    - module: winterBootTests\\fixtures\\headlessapp\\ThrowingModule\n      enabled: true\n";
        $this->assertSame('WINTER-RATE-0007', AppBoot::failure(self::HEADLESS_APP, '')['code']);
        $this->assertSame('WINTER-HTTPCL-0012', AppBoot::failure(self::HEADLESS_APP, $store)['code']);
        $f = AppBoot::failure(self::HEADLESS_APP, $store . $group . $module);
        $this->assertSame('begin() must not run in a headless boot', $f['message'], json_encode($f));
    }

    public function testErrorCodes(): void {
        ErrorCodeAssert::assertCatalog([TestError::class], ['TEST']);
        $src = dirname(__DIR__) . '/src';
        foreach (['/test/WinterTestApplication.php', '/test/WinterTestRunner.php', '/test/WinterTestContext.php',
                     '/stereotype/test/TestBean.php', '/core/app/WinterHeadlessWebApplication.php'] as $file) {
            $scan = ErrorCodeAssert::scanSource((string)file_get_contents($src . $file));
            $this->assertSame([], $scan['uncoded'], $file);
        }
        foreach (TestError::cases() as $case) {
            $this->assertFalse($case->isClientVisible(), $case->name);
        }
    }
}
