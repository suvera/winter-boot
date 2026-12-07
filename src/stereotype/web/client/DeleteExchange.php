<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\web\client;

use Attribute;

/** 2.4+: a DELETE call of an #[HttpExchange] interface method. */
#[Attribute(Attribute::TARGET_METHOD)]
final class DeleteExchange extends HttpExchange {
    public function __construct(string $url = '', ?string $contentType = null, array $accept = [], array $headers = [], bool $nullOn404 = false, ?bool $idempotent = null) {
        parent::__construct(url: $url, method: 'DELETE', contentType: $contentType, accept: $accept, headers: $headers, nullOn404: $nullOn404, idempotent: $idempotent);
    }
}
