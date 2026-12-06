<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\core\web\websocket\WebSocketOriginPolicy;
use dev\winterframework\exception\code\AttrError;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\reflection\Psr4Namespace;
use dev\winterframework\reflection\Psr4Namespaces;
use dev\winterframework\reflection\StereoTypeGuard;
use winterBootTests\fixtures\stereoguard\attr\GuardAttr;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/** Doc 06 C6 (README P8): attributes that would be ignored silently fail boot instead. */
final class RequiresBeanStereoTypeTest extends TestCase {
    private const MODULE = 'winterBootTests\fixtures\stereoguard\attr\GuardModule';

    private static function scan(string $sub, ?StereoTypeGuard $guard = null): ClassResources {
        $scanner = ClassResourceScanner::getDefaultScanner();
        $attrs = $scanner->getDefaultStereoTypes();
        $attrs->addAll([GuardAttr::class]);
        $scanner->setStereoTypeGuard($guard);
        try {
            return $scanner->scan(Psr4Namespaces::ofValues(new Psr4Namespace(
                'winterBootTests\\fixtures\\stereoguard\\' . $sub,
                __DIR__ . '/fixtures/stereoguard/' . $sub
            )), $attrs);
        } finally {
            $scanner->setStereoTypeGuard(null);
        }
    }

    private function failsWith(callable $fn, AttrError $code, string $needle): void {
        try {
            $fn();
        } catch (InvalidSyntaxException $e) {
            $this->assertSame($code, ErrorCodes::of($e));
            $this->assertTrue(str_contains($e->getMessage(), $needle), $e->getMessage());
            return;
        }
        throw new AssertionFailed('expected InvalidSyntaxException ' . $code->value);
    }

    public function testMarkedAttributeOnNonBeanClassFailsScan(): void {
        $this->failsWith(fn() => self::scan('nonbean'), AttrError::REQUIRES_BEAN,
            '#[GuardAttr] on winterBootTests\fixtures\stereoguard\nonbean\NonBean::secret()');
    }

    public function testMarkedAttributeOnUnmappedControllerMethodFails(): void {
        $this->failsWith(fn() => self::scan('unmapped'), AttrError::REQUIRES_MAPPING, 'UnmappedController::helper()');
        $this->assertSame(1, count(self::scan('mapped')), 'a request-mapped method is fine');
    }

    public function testAbstractBaseTraitAndInterfaceAllowed(): void {
        // Only the #[Service] subclass is a bean; it inherits the attributed methods.
        $res = self::scan('inherit');
        $this->assertSame(1, count($res));
        $methods = [];
        $child = null;
        foreach ($res as $r) {
            $child = $r;
        }
        $this->assertSame('winterBootTests\fixtures\stereoguard\inherit\GuardedChild', $child->getClass()->getName());
        foreach ($child->getMethods() as $m) {
            foreach ($m->getAttributes() as $a) {
                if ($a instanceof GuardAttr) {
                    $methods[] = $m->getMethod()->getShortName();
                }
            }
        }
        sort($methods);
        $this->assertSame(['secret', 'traitSecret'], $methods, 'inherited attributes still picked up');
    }

    public function testUnmarkedAttributeOnNonBeanStillIgnored(): void {
        $this->assertSame(0, count(self::scan('plain')));
    }

    public function testRequiresModuleAttributeWithModuleDisabledFailsBoot(): void {
        $this->failsWith(fn() => self::scan('modapp', new StereoTypeGuard([])), AttrError::MODULE_NOT_ENABLED,
            'needs module ' . self::MODULE);
        $this->failsWith(fn() => self::scan('modapp', new StereoTypeGuard(['Other\Module'], [], 'prod')),
            AttrError::MODULE_NOT_ENABLED, 'GuardedService::secret()');
    }

    public function testRequiresModuleAttributeWithModuleEnabledPasses(): void {
        $this->assertSame(1, count(self::scan('modapp', new StereoTypeGuard(['\\' . self::MODULE]))));
        $this->assertSame(1, count(self::scan('modapp')), 'no guard (non-application scan): no module check');
    }

    public function testAllowInertHonouredOnlyInDevProfile(): void {
        $this->assertSame(1, count(self::scan('modapp', new StereoTypeGuard([], [self::MODULE], 'dev'))));
        $this->assertSame(1, count(self::scan('modapp', new StereoTypeGuard([], [self::MODULE], 'test'))));
        foreach (['prod', null, 'Dev'] as $profile) {
            $this->failsWith(fn() => new StereoTypeGuard([], [self::MODULE], $profile), AttrError::ALLOW_INERT_PROFILE,
                'dev or test');
        }
        // An allowInert entry for another module does not cover this one.
        $this->failsWith(fn() => self::scan('modapp', new StereoTypeGuard([], ['Other\Module'], 'dev')),
            AttrError::MODULE_NOT_ENABLED, 'GuardedService');
    }

    public function testUnknownAttributeNameIgnored(): void {
        // A name that does not resolve, and one whose class fails to load, are ignored like PHP does.
        $this->assertSame(1, count(self::scan('unknown', new StereoTypeGuard([]))));
        $this->assertSame(null, StereoTypeGuard::requiredModule('winterBootTests\fixtures\stereoguard\attr\BrokenAttr'));
        $this->assertFalse(StereoTypeGuard::requiresBean('No\Such\Attr'));
    }

    public function testSameHostHelper(): void {
        $this->assertTrue(WebSocketOriginPolicy::sameHost('https://app.example:443', 'APP.example'));
        $this->assertTrue(WebSocketOriginPolicy::sameHost('http://localhost:8080', 'localhost:8080'));
        $this->assertFalse(WebSocketOriginPolicy::sameHost('https://evil.example', 'app.example'));
        $this->assertFalse(WebSocketOriginPolicy::sameHost('http://app.example', 'app.example:8080'));
        $this->assertFalse(WebSocketOriginPolicy::sameHost('null', 'app.example'));
        $this->assertFalse(WebSocketOriginPolicy::sameHost(null, 'app.example'));
        $this->assertFalse(WebSocketOriginPolicy::sameHost('https://app.example', null));
        // isAllowed() keeps its behaviour: no Origin is allowed, same host required when no list is set.
        $this->assertTrue(WebSocketOriginPolicy::isAllowed(null, 'a', []));
        $this->assertTrue(WebSocketOriginPolicy::isAllowed('http://a', 'a', []));
        $this->assertFalse(WebSocketOriginPolicy::isAllowed('http://b', 'a', []));
    }
}
