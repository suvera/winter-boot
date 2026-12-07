<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\web\client;

use Attribute;

/** 2.4+: a POST call of an #[HttpExchange] interface method. */
#[Attribute(Attribute::TARGET_METHOD)]
final class PostExchange extends HttpExchange {
    public function __construct(string $url = '', ?string $contentType = null, array $accept = [], array $headers = [], ?bool $idempotent = null) {
        parent::__construct(url: $url, method: 'POST', contentType: $contentType, accept: $accept, headers: $headers, idempotent: $idempotent);
    }
}
