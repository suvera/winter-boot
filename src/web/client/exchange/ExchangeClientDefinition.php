<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

/** Immutable boot-time description of one #[HttpExchange] interface. */
final class ExchangeClientDefinition {
    /**
     * @param string|null $absoluteBase an absolute class-level url, which replaces the group base URL
     * @param array<string, ExchangeMethod> $methods by method name
     */
    public function __construct(
        public readonly string $interface,
        public readonly string $beanName,
        public readonly string $group,
        public readonly ?string $absoluteBase,
        public readonly array $methods,
    ) {
    }
}
