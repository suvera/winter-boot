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
        // slug, "about:blank" or "custom" (never an app-defined type URI);
        // error_code (2.4+): a framework code, "app" for any other, "none".
        $registry->getOrRegisterCounter(
            'http_error_responses',
            'Error responses rendered as problem details',
            ['status', 'type', 'error_code']
        );
        // Resilience (2.4+): labels are code-defined retry/limiter names
        // (RetryTemplate names are capped per worker), never request data.
        $registry->getOrRegisterCounter(
            'resilience_retry_calls',
            'Retried calls by outcome',
            ['name', 'outcome']
        );
        $registry->getOrRegisterCounter(
            'resilience_retry_attempts',
            'Extra retry attempts',
            ['name']
        );
        $registry->getOrRegisterCounter(
            'resilience_concurrency_rejected',
            'Calls rejected by a concurrency limit',
            ['name']
        );
        $registry->getOrRegisterGauge(
            'resilience_concurrency_in_use',
            'Concurrency-limit permits in use',
            ['name']
        );
        // Scheduled tasks (2.4+): the label is the code-defined task name.
        // Recorded in the scheduler process: visible from /prometheus only
        // with a shared adapter (APC or KV), as for any user process.
        $registry->getOrRegisterCounter(
            'scheduled_task_runs',
            'Scheduled task fires by outcome',
            ['task', 'outcome']
        );
        $registry->getOrRegisterHistogram(
            'scheduled_task_duration_seconds',
            'Scheduled task run duration',
            ['task'],
            [0.1, 1, 10, 60, 600]
        );
        $registry->getOrRegisterHistogram(
            'scheduled_task_lateness_seconds',
            'Scheduled task start minus scheduled fire time',
            ['task'],
            [0.5, 1, 5, 30, 60]
        );
        $registry->getOrRegisterCounter(
            'scheduled_task_lock_lost',
            'onePodOnly leases lost while the task ran',
            ['task']
        );
    }

}
