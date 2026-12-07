<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/RestTemplateTest.php';

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\web\client\HttpEntity;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestRequestCustomizer;
use dev\winterframework\web\client\RestRequestSpec;
use dev\winterframework\web\client\RestTemplate;
use winterBootTests\Support\TestCase;

final class HeaderAddingCustomizer implements RestRequestCustomizer {
    public int $calls = 0;

    public function __construct(private string $name, private string $value) {
    }

    public function customize(RestRequestSpec $spec): RestRequestSpec {
        $this->calls++;
        return $spec->withHeader($this->name, $this->value);
    }
}

/** README P5 (doc 06 C5): per-call request customizers on RestTemplate. */
final class RestRequestCustomizerTest extends TestCase {

    private function customizer(callable $fn): RestRequestCustomizer {
        return new class($fn) implements RestRequestCustomizer {
            /** @var callable */
            private $fn;

            public function __construct(callable $fn) {
                $this->fn = $fn;
            }

            public function customize(RestRequestSpec $spec): RestRequestSpec {
                return ($this->fn)($spec);
            }
        };
    }

    public function testCustomizerAddsHeaderPerCall(): void {
        $transport = new FakeRestClientTransport();
        $transport->queueJson(200, ['ok' => true]);
        $transport->queueJson(200, ['ok' => true]);
        $rest = new RestTemplate($transport);
        $c = new HeaderAddingCustomizer('X-Tenant', 't1');
        $rest->addRequestCustomizer($c);
        $rest->exchange('POST', 'http://api.local/a', new HttpEntity(['x' => 1], ['X-Own' => 'y']));
        $rest->getForObject('http://api.local/b');
        $this->assertSame(2, $c->calls);
        $this->assertSame('t1', $transport->requests[0]['headers']['X-Tenant'] ?? null);
        $this->assertSame('y', $transport->requests[0]['headers']['X-Own'] ?? null);
        $this->assertSame('application/json', $transport->requests[0]['headers']['Content-Type'] ?? null);
        $this->assertSame('t1', $transport->requests[1]['headers']['X-Tenant'] ?? null);
    }

    public function testCustomizersRunInOrderAndSeeMethodUrlAndHeaders(): void {
        $transport = new FakeRestClientTransport();
        $transport->queueJson(200, []);
        $rest = new RestTemplate($transport);
        $seen = [];
        $rest->addRequestCustomizer($this->customizer(function (RestRequestSpec $s) use (&$seen) {
            $seen[] = [$s->method, $s->url, $s->getHeader('x-own')];
            return $s->withHeader('X-Order', '1');
        }));
        $rest->addRequestCustomizer($this->customizer(function (RestRequestSpec $s) use (&$seen) {
            $seen[] = $s->getHeader('X-ORDER');
            return $s->withHeader('X-Order', $s->getHeader('X-Order') . '2');
        }));
        $rest->exchange('get', 'http://api.local/u/{id}', new HttpEntity(null, ['X-Own' => 'v']), 'array', ['id' => 7], ['q' => 'a']);
        $this->assertSame([['GET', 'http://api.local/u/7?q=a', 'v'], '1'], $seen);
        $this->assertSame('12', $transport->requests[0]['headers']['X-Order']);
    }

    public function testCustomizerAppliedToExchangeStream(): void {
        $transport = new FakeRestClientTransport();
        $transport->queueJson(200, 'chunk');
        $rest = new RestTemplate($transport);
        $rest->addRequestCustomizer(new HeaderAddingCustomizer('X-Stream', 's'));
        $items = [];
        $rest->exchangeStream('GET', 'http://api.local/s', null, function ($i) use (&$items) {
            $items[] = $i;
        });
        $this->assertSame('s', $transport->requests[0]['headers']['X-Stream'] ?? null);
        $this->assertSame(['chunk'], $items);
    }

    public function testNoCustomizerUnchangedHeaders(): void {
        $a = new FakeRestClientTransport();
        $a->queueJson(200, []);
        (new RestTemplate($a))->exchange('POST', 'http://api.local/a', new HttpEntity(['x' => 1]));
        $b = new FakeRestClientTransport();
        $b->queueJson(200, []);
        $rest = new RestTemplate($b);
        $rest->addRequestCustomizer($this->customizer(fn(RestRequestSpec $s) => $s));
        $rest->exchange('POST', 'http://api.local/a', new HttpEntity(['x' => 1]));
        $this->assertSame($a->requests, $b->requests);
    }

    public function testCustomizerMayChangePathAndQueryAndRemoveHeaders(): void {
        $transport = new FakeRestClientTransport();
        $transport->queueJson(200, []);
        $rest = new RestTemplate($transport);
        $rest->addRequestCustomizer($this->customizer(
            fn(RestRequestSpec $s) => $s->withUrl('http://api.local/v2/a?version=2')->withoutHeader('user-agent')
        ));
        $rest->getForObject('http://api.local/a');
        $this->assertSame('http://api.local/v2/a?version=2', $transport->requests[0]['url']);
        $this->assertTrue(!isset($transport->requests[0]['headers']['User-Agent']));
    }

    public function testCustomizerCannotChangeSchemeHostOrPort(): void {
        foreach ([
            'host' => 'http://evil.local/a',
            'scheme' => 'https://api.local/a',
            'port' => 'http://api.local:8080/a',
            'userinfo' => 'http://u:p@api.local/a',
        ] as $label => $target) {
            $transport = new FakeRestClientTransport();
            $rest = new RestTemplate($transport);
            // A customizer may build a spec of its own: RestTemplate checks the result, not only withUrl().
            $rest->addRequestCustomizer($this->customizer(
                fn(RestRequestSpec $s) => new RestRequestSpec($s->method, $target, $s->headers)
            ));
            try {
                $rest->getForObject('http://api.local/a?token=SECRET');
                throw new \LogicException("$label change accepted");
            } catch (RestClientException $e) {
                $this->assertSame('WINTER-REST-0009', ErrorCodes::codeOf($e), $label);
                $this->assertTrue(!str_contains($e->getMessage(), 'SECRET'), $label . ': ' . $e->getMessage());
            }
            $this->assertSame([], $transport->requests, $label);
        }
        try {
            (new RestRequestSpec('GET', 'http://api.local/a', []))->withUrl('http://other.local/a');
            throw new \LogicException('withUrl to another host accepted');
        } catch (RestClientException $e) {
            $this->assertSame('WINTER-REST-0009', ErrorCodes::codeOf($e));
        }
        // Same host, default port written out: still the same destination.
        $this->assertSame(
            'http://API.local:80/b',
            (new RestRequestSpec('GET', 'http://api.local/a', []))->withUrl('http://API.local:80/b')->url
        );
    }

    public function testCustomizerHeaderWithCrLfRejected(): void {
        $transport = new FakeRestClientTransport();
        $rest = new RestTemplate($transport);
        $rest->addRequestCustomizer($this->customizer(
            fn(RestRequestSpec $s) => new RestRequestSpec($s->method, $s->url, ['X-Bad' => "a\r\nInjected: 1"])
        ));
        try {
            $rest->getForObject('http://api.local/a');
            throw new \LogicException('CR/LF accepted');
        } catch (RestClientException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'CR/LF'));
        }
        $this->assertSame([], $transport->requests);
        try {
            (new RestRequestSpec('GET', 'http://api.local/a', []))->withHeader('X', "v\n");
            throw new \LogicException('withHeader CR/LF accepted');
        } catch (RestClientException) {
        }
    }

    public function testCloneCopiesTheCustomizerListIndependently(): void {
        $transport = new FakeRestClientTransport();
        $base = new RestTemplate($transport);
        $base->addRequestCustomizer(new HeaderAddingCustomizer('X-Base', 'b'));
        $copy = clone $base;
        $copy->addRequestCustomizer(new HeaderAddingCustomizer('X-Copy', 'c'));
        $this->assertSame(1, count($base->getRequestCustomizers()));
        $this->assertSame(2, count($copy->getRequestCustomizers()));
        $this->assertSame($transport, $copy->getTransport());
        $transport->queueJson(200, []);
        $base->getForObject('http://api.local/a');
        $this->assertTrue(!isset($transport->requests[0]['headers']['X-Copy']));
        $this->assertSame('b', $transport->requests[0]['headers']['X-Base']);
    }
}
