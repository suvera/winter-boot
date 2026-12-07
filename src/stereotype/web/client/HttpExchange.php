<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\web\client;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/**
 * 2.4+: on an interface, declares an HTTP client bean whose implementation
 * Winter Boot generates; on a method, the call it makes (GetExchange and the
 * other subclasses set the HTTP method). Every string may use ${property.key}
 * placeholders, resolved once at boot.
 *
 * Checked by ExchangeMethodFactory at boot, not by init(): a class instead of
 * an interface, or a method without exactly one exchange attribute, stops startup.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class HttpExchange implements StereoType {
    /**
     * @param string $url base URL (class) or path relative to it (method), e.g. '${clients.github.url}' or '/repos/{owner}'
     * @param string $method HTTP method (method level only; GetExchange etc. set it)
     * @param string|null $contentType request Content-Type for the body; default application/json for non-string bodies
     * @param string[] $accept Accept header values; default ['application/json']
     * @param array<string, string> $headers static headers (values may use ${...})
     * @param string $client client group name (class level), default "default"
     * @param string $name bean name (class level), default lcfirst of the short interface name
     * @param bool $nullOn404 method level: a nullable return gives null on 404 instead of throwing
     * @param bool|null $idempotent method level: overrides the method-based default for #[Retryable];
     *        true is required to retry POST/PATCH
     */
    public function __construct(
        public string $url = '',
        public string $method = '',
        public ?string $contentType = null,
        public array $accept = [],
        public array $headers = [],
        public string $client = 'default',
        public string $name = '',
        public bool $nullOn404 = false,
        public ?bool $idempotent = null,
    ) {
    }

    public function init(object $ref): void {
    }
}
