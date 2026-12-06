<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/resilience/RetryableFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\RetryError;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\resilience\concurrent\ConcurrencyLimiter;
use dev\winterframework\resilience\concurrent\ConcurrencyLimiterRegistry;
use dev\winterframework\resilience\concurrent\ConcurrencyLimitExceededException;
use dev\winterframework\resilience\retry\RetryException;
use dev\winterframework\resilience\retry\RetryPolicy;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\resilience\stereotype\Recover;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\test\error\ErrorCodeAssert;
use dev\winterframework\type\StringSet;
use Throwable;
use winterBootTests\Fixtures\Resilience\AmbiguousRecoverFixture;
use winterBootTests\Fixtures\Resilience\PaymentFixture;
use winterBootTests\Fixtures\Resilience\RetryOnController;
use winterBootTests\Fixtures\Resilience\RetryValidationFixture;
use winterBootTests\Support\TestCase;

/** Doc 04 §6.6 error codes (README P10, area RETRY). */
final class RetryErrorCodeTest extends TestCase {

    /** @return array{0: ErrorCode, 1: string} code and message of what $fn throws */
    private function thrown(callable $fn): array {
        try {
            $fn();
        } catch (Throwable $e) {
            return [ErrorCodes::of($e), $e->getMessage()];
        }
        throw new \RuntimeException('nothing thrown');
    }

    private function initOf(string $class, string $method): callable {
        $m = new \ReflectionMethod($class, $method);
        $attr = $m->getAttributes(Retryable::class)[0]->newInstance();
        return fn() => $attr->init(RefMethod::getInstance($m));
    }

    public function testEveryExceptionHasSpecificCode(): void {
        ErrorCodeAssert::assertCatalog([RetryError::class], ['RETRY']);
        $this->assertSame('WINTER-RETRY-0001', ErrorCodes::codeOf(new RetryException('n', 3, [])));
        $this->assertSame('WINTER-RETRY-0002', ErrorCodes::codeOf(new ConcurrencyLimitExceededException('n', 2)));
        $src = dirname(__DIR__) . '/src';
        foreach (['/resilience', '/core/aop'] as $dir) {
            $scan = ErrorCodeAssert::scanDirectory($src . $dir);
            $uncoded = array_filter($scan['uncoded'], fn($k) => $dir === '/resilience' || $k === 'AopInvocation.php', ARRAY_FILTER_USE_KEY);
            $this->assertSame([], $uncoded, $dir);
        }
    }

    public function testOnlyConcurrencyLimitIsClientVisible(): void {
        foreach (RetryError::cases() as $c) {
            $this->assertSame($c === RetryError::CONCURRENCY_LIMIT, $c->isClientVisible(), $c->name);
        }
        $this->assertSame('Service temporarily overloaded', RetryError::CONCURRENCY_LIMIT->template());
    }

    public function testBootErrorsCarryCodes(): void {
        [$c, $m] = $this->thrown($this->initOf(RetryOnController::class, 'get'));
        $this->assertSame(RetryError::RETRYABLE_NOT_ALLOWED, $c);
        $this->assertTrue(str_contains($m, 'not allowed on a RestController'), $m);
        $this->assertSame(RetryError::RETRYABLE_NOT_ALLOWED, $this->thrown($this->initOf(RetryValidationFixture::class, 'byRef'))[0]);
        $this->assertSame(RetryError::RETRYABLE_NOT_ALLOWED, $this->thrown($this->initOf(RetryValidationFixture::class, 'lazy'))[0]);
        [$c, $m] = $this->thrown($this->initOf(RetryValidationFixture::class, 'zero'));
        $this->assertSame(RetryError::INVALID_RETRY_ATTRIBUTE, $c);
        $this->assertTrue(str_contains($m, 'maxAttempts'), $m);
        $this->assertSame(RetryError::INVALID_RETRY_ATTRIBUTE, $this->thrown($this->initOf(RetryValidationFixture::class, 'unknownClass'))[0]);
        $this->assertSame(RetryError::INVALID_RETRY_ATTRIBUTE, $this->thrown(fn() => RetryPolicy::builder()->maxAttempts(0)->build())[0]);

        $scanner = ClassResourceScanner::getDefaultScanner();
        $attrs = StringSet::ofArray(array_merge(iterator_to_array($scanner->getDefaultStereoTypes()),
            [Retryable::class, Recover::class, ConcurrencyLimit::class,
                \dev\winterframework\txn\stereotype\Transactional::class]));
        $res = ClassResources::ofValues($scanner->scanClass(PaymentFixture::class, $attrs));
        [$c, $m] = $this->thrown(fn() => (new RetryPolicyRegistry())->configure($res, new McpTestProps()));
        $this->assertSame(RetryError::UNKNOWN_POLICY, $c);
        $this->assertTrue(str_contains($m, 'unknown policy "payments"'), $m);
        $this->assertSame(RetryError::INVALID_RETRY_ATTRIBUTE, $this->thrown(fn() => (new RetryPolicyRegistry())
            ->configure(ClassResources::ofValues(), new McpTestProps(['winter.resilience.retry.default.maxAttempts' => 'x'])))[0]);

        [$c, $m] = $this->thrown(fn() => FallbackMethodResolver::candidates(AmbiguousRecoverFixture::class,
            new \ReflectionMethod(AmbiguousRecoverFixture::class, 'work')));
        $this->assertSame(RetryError::INVALID_RECOVER, $c);
        $this->assertTrue(str_contains($m, 'Ambiguous'), $m);

        $reg = new ConcurrencyLimiterRegistry();
        $reg->configure(ClassResources::ofValues(), new McpTestProps());
        $reg->limitFor(new ConcurrencyLimit(limit: 4, name: 'shared'), 'A::a');
        [$c, $m] = $this->thrown(fn() => $reg->limitFor(new ConcurrencyLimit(limit: 5, name: 'shared'), 'A::b'));
        $this->assertSame(RetryError::INVALID_CONCURRENCY_LIMIT, $c);
        $this->assertTrue(str_contains($m, 'shared limiters need one limit'), $m);
        $this->assertSame(RetryError::INVALID_CONCURRENCY_LIMIT, $this->thrown(fn() => new ConcurrencyLimiter('x', 0))[0]);
    }
}
