<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/resilience/RetryableFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\exception\AnnotationException;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\type\StringSet;
use dev\winterframework\reflection\ClassResourceScanner;
use winterBootTests\Fixtures\Resilience\AmbiguousRecoverFixture;
use winterBootTests\Fixtures\Resilience\PaymentFixture;
use winterBootTests\Fixtures\Resilience\RecoverMatchFixture;
use winterBootTests\Fixtures\Resilience\RetryOnController;
use winterBootTests\Fixtures\Resilience\RetryValidationFixture;
use winterBootTests\Support\TestCase;

/** Design 04 §6.1: boot-time validation of #[Retryable] and #[Recover]. */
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
            [Retryable::class, \dev\winterframework\resilience\stereotype\Recover::class,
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

    public function testAmbiguousRecoverFails(): void {
        try {
            FallbackMethodResolver::candidates(AmbiguousRecoverFixture::class,
                new \ReflectionMethod(AmbiguousRecoverFixture::class, 'work'));
            $this->assertTrue(false, 'must fail');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'Ambiguous'), $e->getMessage());
        }
    }

    public function testRecoverMostSpecificWins(): void {
        $c = FallbackMethodResolver::candidates(RecoverMatchFixture::class,
            new \ReflectionMethod(RecoverMatchFixture::class, 'work'));
        $types = array_keys($c);
        sort($types);
        $this->assertSame([\Exception::class, \RuntimeException::class, \Throwable::class], $types,
            'wrong args and wrong return types are not candidates');
        $this->assertSame('specific', FallbackMethodResolver::select($c, new \UnexpectedValueException('x'))->getName());
        $this->assertSame('generic', FallbackMethodResolver::select($c, new \LogicException('x'))->getName());
        $this->assertSame('explicitOne', FallbackMethodResolver::select($c, new \Error('x'))->getName());
        $this->assertSame([], FallbackMethodResolver::candidates(RecoverMatchFixture::class,
            new \ReflectionMethod(RecoverMatchFixture::class, 'nothing')), 'void matches only void');
    }

    public function testRecoverWithoutArgsMatches(): void {
        $c = FallbackMethodResolver::candidates(RecoverMatchFixture::class,
            new \ReflectionMethod(RecoverMatchFixture::class, 'work'));
        $m = $c[\Exception::class];
        $e = new \LogicException('x');
        $this->assertSame([$e], FallbackMethodResolver::arguments($m, $e, [7]));
        $this->assertSame([$e, 7], FallbackMethodResolver::arguments($c[\RuntimeException::class], $e, [7]));
    }

    public function testExplicitRecover(): void {
        $c = FallbackMethodResolver::candidates(RecoverMatchFixture::class,
            new \ReflectionMethod(RecoverMatchFixture::class, 'explicit'), 'explicitOne');
        $this->assertSame([\Throwable::class], array_keys($c));
        try {
            FallbackMethodResolver::candidates(RecoverMatchFixture::class,
                new \ReflectionMethod(RecoverMatchFixture::class, 'explicitUnmarked'), 'notMarked');
            $this->assertTrue(false, 'must fail');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'must carry #[Recover]'), $e->getMessage());
        }
    }
}
