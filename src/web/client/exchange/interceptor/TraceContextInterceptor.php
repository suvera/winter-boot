<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange\interceptor;

use dev\winterframework\telemetry\WinterTelemetry;
use dev\winterframework\web\client\exchange\ClientExecution;
use dev\winterframework\web\client\exchange\ClientRequest;
use dev\winterframework\web\client\exchange\ClientResponse;
use dev\winterframework\web\client\exchange\HttpClientInterceptor;
use Throwable;

/**
 * With OpenTelemetry active: a client span "HTTP <METHOD> <template>" and a
 * W3C traceparent header on the call. Without it: a no-op.
 */
final class TraceContextInterceptor implements HttpClientInterceptor {

    public function intercept(ClientRequest $request, ClientExecution $next): ClientResponse {
        if (!interface_exists(\OpenTelemetry\API\Trace\TracerProviderInterface::class) || !WinterTelemetry::isEnabled()) {
            return $next->execute($request);
        }
        $template = $request->target->template === '' ? '/' : $request->target->template;
        $span = \OpenTelemetry\API\Globals::tracerProvider()->getTracer('dev.winterframework.http-client')
            ->spanBuilder('HTTP ' . $request->method . ' ' . $template)
            ->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT)
            ->setAttribute('http.method', $request->method)
            ->setAttribute('http.route', $template)
            ->setAttribute('server.address', $request->host())
            ->startSpan();
        $scope = $span->activate();
        try {
            $carrier = [];
            \OpenTelemetry\API\Trace\Propagation\TraceContextPropagator::getInstance()->inject($carrier);
            foreach ($carrier as $name => $value) {
                $request = $request->withHeader((string)$name, (string)$value);
            }
            $response = $next->execute($request);
            $span->setAttribute('http.status_code', $response->status);
            if ($response->stream !== null) {
                $s = $response->stream;
                $span->setAttribute('stream.outcome', $s->isCompleted() ? 'completed'
                    : ($s->isCancelled() ? 'cancelled' : ($s->isAborted() ? 'aborted' : 'ended')));
            }
            if ($response->status >= 500) {
                $span->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR);
            }
            return $response;
        } catch (Throwable $e) {
            $span->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, $e::class);
            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
