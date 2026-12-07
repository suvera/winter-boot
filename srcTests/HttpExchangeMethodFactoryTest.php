<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/httpclient/GitHubFixtures.php';
require_once __DIR__ . '/fixtures/httpclient/InvalidClients.php';

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\web\client\exchange\ExchangeMethod;
use dev\winterframework\web\client\exchange\ExchangeMethodFactory;
use Throwable;
use winterBootTests\Fixtures\HttpClient\GitHubClient;
use winterBootTests\Fixtures\HttpClient\Invalid;
use winterBootTests\Fixtures\HttpClient\PlaceholderClient;
use winterBootTests\Support\TestCase;

/** Doc 08 §6.1-§6.7: every startup rule of #[HttpExchange] interfaces, with its HTTPCL code. */
final class HttpExchangeMethodFactoryTest extends TestCase {

    /** @return array{0: string, 1: string} code and message */
    private function rejected(string $interface, array $props = []): array {
        try {
            ExchangeMethodFactory::forInterface($interface, fn(string $k) => $props[$k] ?? null);
        } catch (Throwable $e) {
            return [ErrorCodes::codeOf($e), $e->getMessage()];
        }
        throw new \LogicException($interface . ' was accepted');
    }

    private function assertRejected(string $interface, string $code, string $fragment = ''): void {
        [$got, $msg] = $this->rejected($interface);
        $this->assertSame($code, $got, $interface . ': ' . $msg);
        if ($fragment !== '') {
            $this->assertTrue(str_contains($msg, $fragment), $interface . ': ' . $msg);
        }
    }

    public function testValidInterfaceBuildsMethodMetadata(): void {
        $d = ExchangeMethodFactory::forInterface(GitHubClient::class);
        $this->assertSame('gitHubClient', $d->beanName);
        $this->assertSame('github', $d->group);
        $this->assertNull($d->absoluteBase);
        $get = $d->methods['getRepo'];
        $this->assertSame('GET', $get->httpMethod);
        $this->assertSame('/repos/{owner}/{repo}', $get->template);
        $this->assertSame(['kind' => 'dto', 'class' => \winterBootTests\Fixtures\HttpClient\Repo::class, 'nullable' => false], $get->returns);
        $this->assertSame('list', $d->methods['list']->returns['kind']);
        $this->assertSame('map', $d->methods['byName']->returns['kind']);
        $this->assertSame('entity', $d->methods['createIssue']->returns['kind']);
        $this->assertSame('array', $d->methods['createIssue']->returns['body']['kind']);
        $this->assertSame(['X-Class' => 'c', 'X-Shared' => 'method'], $d->methods['createIssue']->headers);
        $this->assertSame('stream', $d->methods['chat']->returns['kind']);
        $this->assertSame('sse', $d->methods['chat']->decoder);
        $this->assertSame(ExchangeMethod::BIND_FORM, $d->methods['form']->bindings[0]['kind']);
        $this->assertSame('application/x-www-form-urlencoded', $d->methods['form']->contentType);
        $this->assertTrue($d->methods['chatRetried']->idempotent);
        $this->assertFalse($d->methods['chat']->idempotent);
    }

    public function testPathVariablesMustMatchTemplate(): void {
        $this->assertRejected(Invalid\PathMismatch::class, 'WINTER-HTTPCL-0005', '{b}');
        $this->assertRejected(Invalid\PathExtra::class, 'WINTER-HTTPCL-0005', 'no {placeholder} for b');
    }

    public function testDotSegmentsAndAbsoluteMethodUrlRejected(): void {
        foreach ([Invalid\DotSegments::class, Invalid\EncodedDotSegments::class, Invalid\QueryInTemplate::class,
                     Invalid\DoubleSlash::class, Invalid\AbsoluteMethodUrl::class, Invalid\UserInfoBase::class,
                     Invalid\FtpBase::class] as $i) {
            $this->assertRejected($i, 'WINTER-HTTPCL-0004');
        }
        [, $msg] = $this->rejected(Invalid\UserInfoBase::class);
        $this->assertTrue(!str_contains($msg, 'pw'), 'userinfo echoed: ' . $msg);
    }

    public function testBodyOnGetRejectedDeleteAllowed(): void {
        $this->assertRejected(Invalid\BodyOnGet::class, 'WINTER-HTTPCL-0006', 'GET');
        $this->assertRejected(Invalid\FormAndBody::class, 'WINTER-HTTPCL-0006');
        $d = ExchangeMethodFactory::forInterface(Invalid\BodyOnDelete::class);
        $this->assertSame(ExchangeMethod::BIND_BODY, $d->methods['del']->bindings[0]['kind']);
    }

    public function testUnsupportedReturnTypesRejected(): void {
        foreach ([Invalid\UnionReturn::class, Invalid\MixedReturn::class, Invalid\GeneratorReturn::class] as $i) {
            $this->assertRejected($i, 'WINTER-HTTPCL-0007');
        }
    }

    public function testByRefVariadicStaticRejected(): void {
        foreach ([Invalid\ByRef::class, Invalid\Variadic::class, Invalid\StaticMethod::class,
                     Invalid\UnboundParam::class, Invalid\ObjectDefault::class] as $i) {
            $this->assertRejected($i, 'WINTER-HTTPCL-0007');
        }
    }

    public function testClassInsteadOfInterfaceRejected(): void {
        $this->assertRejected(Invalid\NotInterface::class, 'WINTER-HTTPCL-0001', 'RestTemplate');
    }

    public function testMissingExchangeAttributeOnMethodRejected(): void {
        $this->assertRejected(Invalid\MissingAttr::class, 'WINTER-HTTPCL-0002');
    }

    public function testPlaceholdersResolvedAndMissingKeyNamed(): void {
        $d = ExchangeMethodFactory::forInterface(PlaceholderClient::class, fn(string $k) => $k === 'test.http.base' ? 'https://p.test' : null);
        $this->assertSame('https://p.test/api', $d->absoluteBase);
        $this->assertSame('/ping', $d->methods['ping']->template);
        $this->assertRejected(Invalid\MissingProperty::class, 'WINTER-HTTPCL-0004', '"missing.key"');
    }

    public function testOnlyRetryableAopAttributeAllowed(): void {
        $this->assertRejected(Invalid\WithCircuitBreaker::class, 'WINTER-HTTPCL-0009', 'only #[Retryable]');
        $this->assertRejected(Invalid\WithCacheable::class, 'WINTER-HTTPCL-0009', '#[Cacheable]');
    }

    public function testRetryableOnPostRequiresIdempotent(): void {
        $this->assertRejected(Invalid\RetryOnPost::class, 'WINTER-HTTPCL-0008', 'idempotent: true');
        $d = ExchangeMethodFactory::forInterface(Invalid\RetryOnIdempotentPatch::class);
        $this->assertTrue($d->methods['patch']->idempotent);
    }

    public function testFallbackMethodOnInterfaceRejected(): void {
        $this->assertRejected(Invalid\RetryWithFallback::class, 'WINTER-HTTPCL-0009', 'fallbackMethod');
    }
}
