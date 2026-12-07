<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\core\context\ApplicationContext;

/** Bean provider of #[HttpExchange] clients: one proxy per interface, created on first lookup. */
final class HttpExchangeClientFactory {
    public function __construct(
        private readonly HttpClientGroupRegistry $registry,
        private readonly ApplicationContext $ctx
    ) {
    }

    public function create(string $interface): object {
        return $this->registry->create($interface, $this->ctx);
    }
}
