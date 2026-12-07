<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider;

use dev\winterframework\ai\AiProperties;
use dev\winterframework\ai\chat\ChatModel;
use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\exception\AiException;
use dev\winterframework\ai\exception\AiProviderException;
use dev\winterframework\resilience\retry\RetryPolicy;
use dev\winterframework\resilience\retry\RetryTemplate;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\client\HttpEntity;
use dev\winterframework\web\client\HttpStatusCodeException;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestClientTimeoutException;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\web\client\StreamDecodeException;
use dev\winterframework\web\client\StreamDecoder;
use Throwable;

/**
 * Shared transport of the HTTP chat models (2.4+): one dedicated
 * RestTemplate per model (never the application's), a streamed POST, the
 * provider error mapping and retries through doc 04's RetryTemplate.
 *
 * A call is retried only while no text reached the caller, and only for
 * 408/429/502/503/504/529, connect errors and first-byte timeouts. Under
 * Swoole the call never blocks the worker (exchangeStream), redirects are
 * not followed, and the API key is sent as a header, never in a URL.
 */
abstract class HttpChatModel implements ChatModel {
    use Wlf4p;

    private const RETRYABLE = [
        'rate_limited', 'overloaded', AiProviderException::UNAVAILABLE,
        AiProviderException::CONNECT_FAILED, AiProviderException::TIMEOUT,
    ];

    public function __construct(
        protected readonly AiProperties $props,
        protected readonly RestTemplate $rest,
        private readonly ?RetryTemplate $retry = null,
    ) {
    }

    /** A RestTemplate for provider calls: timeouts from winter.ai, errors thrown, no shared customizers. */
    public static function restTemplate(AiProperties $props): RestTemplate {
        $rest = new RestTemplate(null, max($props->idleTimeout, 1.0), $props->connectTimeout);
        $rest->setStreamIdleTimeout($props->idleTimeout);
        $rest->setThrowOnError(true);
        return $rest;
    }

    abstract protected function url(): string;

    /** @return array<string, string> */
    abstract protected function headers(): array;

    abstract protected function body(ChatRequest $request): array;

    abstract protected function newAssembler(ChatRequest $request): StreamAssembler;

    public function getDefaultModel(): string {
        return $this->props->model;
    }

    public function stream(ChatRequest $request, callable $onText, ?CancellationToken $cancel = null): ChatResponse {
        $body = $this->body($request);
        $headers = $this->props->headers + $this->headers();
        $emitted = false;
        $relay = static function (string $text) use ($onText, &$emitted): void {
            $emitted = true;
            $onText($text);
        };
        $policy = RetryPolicy::builder()
            ->maxAttempts($this->props->maxRetries + 1)
            ->backoff(1000, 2.0, 20000, 0.2)
            // Never after output reached the caller, never after a cancel.
            ->retryIf(static function (Throwable $t) use (&$emitted, $cancel): bool {
                return !$emitted && !($cancel?->isCancelled() ?? false)
                    && $t instanceof AiException && in_array($t->getAiCode(), self::RETRYABLE, true);
            })
            ->build();
        return ($this->retry ?? RetryTemplate::create())->execute(
            fn(): ChatResponse => $this->attempt($request, $body, $headers, $relay, $cancel),
            $policy,
            'ai.' . $this->getProvider()
        );
    }

    private function attempt(ChatRequest $request, array $body, array $headers, callable $onText, ?CancellationToken $cancel): ChatResponse {
        $assembler = $this->newAssembler($request);
        try {
            $result = $this->rest->exchangeStream(
                'POST',
                $this->url(),
                new HttpEntity($body, $headers),
                static fn(mixed $item): bool => $assembler->accept($item, $onText),
                StreamDecoder::sse(),
                $cancel
            );
        } catch (HttpStatusCodeException $e) {
            throw ProviderErrors::fromHttp($e, $this->getProvider());
        } catch (RestClientTimeoutException $e) {
            throw AiProviderException::of($assembler->hasOutput()
                ? AiProviderException::STREAM_INTERRUPTED : AiProviderException::TIMEOUT, $e);
        } catch (StreamDecodeException $e) {
            throw AiProviderException::of(AiProviderException::ERROR, $e);
        } catch (RestClientException $e) {
            throw AiProviderException::of($assembler->hasOutput()
                ? AiProviderException::STREAM_INTERRUPTED : AiProviderException::CONNECT_FAILED, $e);
        }
        $failure = $assembler->failure();
        if ($failure !== null) {
            throw $failure;
        }
        if ($result->isCancelled() || ($cancel !== null && $cancel->isCancelled() && !$assembler->isComplete())) {
            return $assembler->response(true);
        }
        if (!$assembler->isComplete()) {
            // The body ended before the provider's end marker.
            throw AiProviderException::of($assembler->hasOutput()
                ? AiProviderException::STREAM_INTERRUPTED : AiProviderException::UNAVAILABLE);
        }
        return $assembler->response(false);
    }
}
