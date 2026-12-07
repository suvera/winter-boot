<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\web\client\RestTemplate;

/**
 * Programmatic configuration of #[HttpExchange] client groups (2.4+). Every
 * #[Component]/#[Service]/#[Configuration] bean implementing it is called once
 * per group at boot, in the master before the fork. It must do no I/O
 * (no connections, no HTTP calls) here or in its constructor.
 */
interface HttpClientGroupConfigurer {
    /** $template is the group's own RestTemplate (never a shared bean); configure it only here. */
    public function configure(string $group, RestTemplate $template, HttpClientGroupSpec $spec): void;
}
