<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/resilience/RetryableFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RetryError;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\type\StringSet;
use dev\winterframework\reflection\ClassResourceScanner;
use winterBootTests\Fixtures\Resilience\PaymentFixture;
use winterBootTests\Fixtures\Resilience\ConcreteRetryBean;
use winterBootTests\Fixtures\Resilience\ConcreteRetryBeanWithoutFallback;
use winterBootTests\Fixtures\Resilience\FallbackFixture;
use winterBootTests\Fixtures\Resilience\MissingFallbackFixture;
use winterBootTests\Fixtures\Resilience\RetryOnController;
use winterBootTests\Fixtures\Resilience\RetryValidationFixture;
use winterBootTests\Support\TestCase;

/** Design 04 §6.1: startup validation of #[Retryable] and its fallbackMethod. */
final class RetryableValidationTest extends TestCase {

    private function initFails(string $class, string $method, string $needle): void {
        $m = new \ReflectionMethod($class, $method);
        /** @var Retryable $attr */
        $attr = $m->getAttributes(Retryable::class)[0]->newInstance();
        try {
            $attr->init(RefMethod::getInstance($m));
            $this->assertTrue(false, $method . ' must fail');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), $needle), $e->getMessage());
        }
    }

    public function testRejectedOnRestController(): void {
        $this->initFails(RetryOnController::class, 'get', 'not allowed on a RestController');
    }

    public function testRejectedWithByRefParam(): void {
        $this->initFails(RetryValidationFixture::class, 'byRef', 'by-reference');
    }

    public function testRejectedOnGeneratorReturn(): void {
        $this->initFails(RetryValidationFixture::class, 'lazy', 'RetryTemplate');
    }

    public function testRejectedBadValuesAndClasses(): void {
        $this->initFails(RetryValidationFixture::class, 'zero', 'maxAttempts');
        $this->initFails(RetryValidationFixture::class, 'unknownClass', 'unknown class');
    }

    public function testUnknownPolicyFails(): void {
        $scanner = ClassResourceScanner::getDefaultScanner();
        $attrs = StringSet::ofArray(array_merge(iterator_to_array($scanner->getDefaultStereoTypes()),
            [Retryable::class,
                \dev\winterframework\resilience\stereotype\ConcurrencyLimit::class,
                \dev\winterframework\txn\stereotype\Transactional::class]));
        $res = ClassResources::ofValues($scanner->scanClass(PaymentFixture::class, $attrs));
        try {
            (new RetryPolicyRegistry())->configure($res, new McpTestProps());
            $this->assertTrue(false, 'boot must fail');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'unknown policy "payments"'), $e->getMessage());
        }
        (new RetryPolicyRegistry())->configure($res, new McpTestProps([
            'winter.resilience.retry.policies.payments.maxAttempts' => 2,
        ]));
    }

    private static function resolveFails(string $class, string $fallback, string $needle): void {
        try {
            FallbackMethodResolver::resolve($class, new \ReflectionMethod($class, 'work'), $fallback);
            throw new \winterBootTests\Support\AssertionFailed($fallback . ' accepted');
        } catch (AnnotationException $e) {
            if (!str_contains($e->getMessage(), $needle) || $e->getWinterErrorCode() !== RetryError::INVALID_RECOVER) {
                throw new \winterBootTests\Support\AssertionFailed('wrong failure for ' . $fallback . ': ' . $e->getMessage());
            }
        }
    }

    public function testNoFallbackNamed(): void {
        $this->assertSame(null, FallbackMethodResolver::resolve(FallbackFixture::class,
            new \ReflectionMethod(FallbackFixture::class, 'work'), ''));
    }

    public function testValidFallbacks(): void {
        $work = new \ReflectionMethod(FallbackFixture::class, 'work');
        $this->assertSame('onlyException', FallbackMethodResolver::resolve(FallbackFixture::class, $work, 'onlyException')->getName());
        $this->assertSame('withArgs', FallbackMethodResolver::resolve(FallbackFixture::class, $work, 'withArgs')->getName());
        $this->assertSame('inherited', FallbackMethodResolver::resolve(FallbackFixture::class, $work, 'inherited')->getName(),
            'a protected method of a parent class');
        $this->assertSame('voidFallback', FallbackMethodResolver::resolve(FallbackFixture::class,
            new \ReflectionMethod(FallbackFixture::class, 'nothing'), 'voidFallback')->getName());
    }

    public function testInvalidFallbacksFail(): void {
        self::resolveFails(FallbackFixture::class, 'nope', 'has no method nope()');
        self::resolveFails(FallbackFixture::class, 'work', 'cannot be its own fallback');
        self::resolveFails(FallbackFixture::class, 'hidden', 'public or protected, non-static');
        self::resolveFails(FallbackFixture::class, 'statik', 'public or protected, non-static');
        self::resolveFails(FallbackFixture::class, 'noException', 'first parameter of noException() must be typed Throwable');
        self::resolveFails(FallbackFixture::class, 'exceptionLast', 'first parameter of exceptionLast()');
        self::resolveFails(FallbackFixture::class, 'wrongArgType', 'incompatible type');
        self::resolveFails(FallbackFixture::class, 'wrongReturn', 'incompatible return type');
        self::resolveFails(FallbackFixture::class, 'voidFallback', 'incompatible return type');
        self::resolveFails(FallbackFixture::class, 'unionException', 'must be one Throwable class, not LogicException|RuntimeException');
    }

    public function testFallbackRunsOnlyForItsExceptionType(): void {
        $m = FallbackMethodResolver::resolve(FallbackFixture::class,
            new \ReflectionMethod(FallbackFixture::class, 'work'), 'onlyException');
        $this->assertTrue(FallbackMethodResolver::applies($m, new \UnexpectedValueException('x')));
        $this->assertFalse(FallbackMethodResolver::applies($m, new \LogicException('x')));
        $e = new \RuntimeException('x');
        $this->assertSame([$e], FallbackMethodResolver::arguments($m, $e, [7]));
        $w = FallbackMethodResolver::resolve(FallbackFixture::class, new \ReflectionMethod(FallbackFixture::class, 'work'), 'withArgs');
        $this->assertSame([$e, 7], FallbackMethodResolver::arguments($w, $e, [7]));
    }

    public function testVariadicMustMatch(): void {
        $many = new \ReflectionMethod(FallbackFixture::class, 'many');
        $ok = FallbackMethodResolver::resolve(FallbackFixture::class, $many, 'manyOk');
        $e = new \RuntimeException('x');
        $this->assertSame([$e, 'fast', 'a', 'b'], FallbackMethodResolver::arguments($ok, $e, ['fast', 'a', 'b'], $many));
        try {
            FallbackMethodResolver::resolve(FallbackFixture::class, $many, 'manyNotVariadic');
            $this->assertTrue(false, 'a non-variadic fallback would drop values');
        } catch (AnnotationException $ex) {
            $this->assertTrue(str_contains($ex->getMessage(), 'variadic in both methods'), $ex->getMessage());
        }
    }

    public function testNamedAndOmittedArgumentsReachTheFallback(): void {
        $priced = new \ReflectionMethod(FallbackFixture::class, 'priced');
        $fb = new \ReflectionMethod(FallbackFixture::class, 'withArgs');   // only needs >1 parameter
        $e = new \RuntimeException('x');
        $this->assertSame([$e, 'a', 1, 'pc'], FallbackMethodResolver::arguments($fb, $e, ['a'], $priced));
        $this->assertSame([$e, 'a', 1, 'kg'], FallbackMethodResolver::arguments($fb, $e, ['a', 'unit' => 'kg'], $priced));
        $this->assertSame([$e, 'a', 3, 'pc'], FallbackMethodResolver::arguments($fb, $e, ['sku' => 'a', 'qty' => 3], $priced));
    }

    public function testMissingFallbackFailsWhenScanned(): void {
        // Retryable::init() runs when the class is scanned, before any call.
        $this->initFails(MissingFallbackFixture::class, 'work', "fallbackMethod: 'nope'");
    }

    public function testConcreteDeclaringClassMustHaveTheFallback(): void {
        $this->initFails(\winterBootTests\Fixtures\Resilience\ConcreteRetryParent::class, 'work', 'has no method later()');
    }

    public function testMissingFallbackFailsStartup(): void {
        $scanner = ClassResourceScanner::getDefaultScanner();
        $attrs = StringSet::ofArray(array_merge(iterator_to_array($scanner->getDefaultStereoTypes()), [Retryable::class]));
        // The abstract base leaves the fallback to its subclass, so scanning it passes;
        // the bean class is checked by RetryPolicyRegistry::configure() at startup.
        $ok = ClassResources::ofValues($scanner->scanClass(ConcreteRetryBean::class, $attrs));
        (new RetryPolicyRegistry())->configure($ok, new McpTestProps());
        $bad = ClassResources::ofValues($scanner->scanClass(ConcreteRetryBeanWithoutFallback::class, $attrs));
        try {
            (new RetryPolicyRegistry())->configure($bad, new McpTestProps());
            $this->assertTrue(false, 'startup must fail');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), ConcreteRetryBeanWithoutFallback::class . ' has no method later()'),
                $e->getMessage());
        }
    }
}
