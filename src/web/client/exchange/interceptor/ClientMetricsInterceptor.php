<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange\interceptor;

use Closure;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\client\RestClientTimeoutException;
use dev\winterframework\web\client\exchange\ClientExecution;
use dev\winterframework\web\client\exchange\ClientRequest;
use dev\winterframework\web\client\exchange\ClientResponse;
use dev\winterframework\web\client\exchange\HttpClientInterceptor;
use Throwable;

/**
 * Prometheus http_client_request_duration{client, method, uri, status} and
 * http_client_errors{client, uri, kind}; uri is the path template, so label
 * values are bounded by the declared methods. A stream is measured until it
 * ended. Logs the call at DEBUG with the template, never values or the query.
 */
final class ClientMetricsInterceptor implements HttpClientInterceptor {
    use Wlf4p;

    public const DURATION = 'http_client_request_duration';
    public const ERRORS = 'http_client_errors';

    /** @param Closure(): ?PrometheusMetricRegistry|null $metrics */
    public function __construct(private readonly string $group, private readonly ?Closure $metrics) {
    }

    public function intercept(ClientRequest $request, ClientExecution $next): ClientResponse {
        $start = hrtime(true);
        $uri = $request->target->template === '' ? '/' : $request->target->template;
        try {
            $response = $next->execute($request);
        } catch (Throwable $e) {
            $this->record($request, $uri, 'IO_ERROR', $start);
            $this->incr(['client' => $this->group, 'uri' => $uri,
                'kind' => $e instanceof RestClientTimeoutException ? 'timeout' : 'transport']);
            throw $e;
        }
        $this->record($request, $uri, (string)$response->status, $start);
        if ($response->status >= 400) {
            $this->incr(['client' => $this->group, 'uri' => $uri, 'kind' => 'status']);
        }
        return $response;
    }

    private function record(ClientRequest $request, string $uri, string $status, int $start): void {
        $seconds = (hrtime(true) - $start) / 1e9;
        self::logDebug('HTTP client ' . $request->target->shortKey() . ' ' . $request->method . ' ' . $request->host()
            . $uri . ' -> ' . $status . ' (' . round($seconds * 1000, 1) . ' ms)');
        $registry = $this->registry();
        if ($registry === null) {
            return;
        }
        try {
            $registry->observe(self::DURATION, $seconds,
                ['client' => $this->group, 'method' => $request->method, 'uri' => $uri, 'status' => $status]);
        } catch (Throwable $e) {
            self::logDebug('Could not record ' . self::DURATION . ': ' . $e::class);
        }
    }

    private function incr(array $labels): void {
        try {
            $this->registry()?->incr(self::ERRORS, $labels);
        } catch (Throwable $e) {
            self::logDebug('Could not record ' . self::ERRORS . ': ' . $e::class);
        }
    }

    private function registry(): ?PrometheusMetricRegistry {
        try {
            return $this->metrics === null ? null : ($this->metrics)();
        } catch (Throwable) {
            return null;
        }
    }
}
