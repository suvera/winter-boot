<?php
declare(strict_types=1);

namespace dev\winterframework\io\metrics\prometheus;

class DefaultPrometheusMetricProvider implements PrometheusMetricProvider {

    public function provide(PrometheusMetricRegistry $registry): void {

        $registry->getOrRegisterHistogram(
            'http_request_duration',
            'Http Request Duration',
            ['path', 'method'],
            [0.01, 0.1, 1, 5]
        );

        // Labels are bounded: route templates, methods, two phases and the
        // constraint code set (never field paths or values).
        $registry->getOrRegisterCounter(
            'http_validation_failures',
            'Request validation violations',
            ['path', 'method', 'phase', 'code']
        );
        // Problem-details error responses: the status code and the framework
        // slug, "about:blank" or "custom" (never an app-defined type URI).
        $registry->getOrRegisterCounter(
            'http_error_responses',
            'Error responses rendered as problem details',
            ['status', 'type']
        );
    }

}