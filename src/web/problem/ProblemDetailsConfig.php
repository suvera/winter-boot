<?php

declare(strict_types=1);

namespace dev\winterframework\web\problem;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\exception\code\WebError;

/**
 * `winter.web.problemdetails.*` (2.4+), read once at boot. Immutable, so
 * the singleton error controller may share it across coroutines.
 */
final class ProblemDetailsConfig {
    public const PREFIX = 'winter.web.problemdetails.';

    public function __construct(
        public readonly bool $enabled = false,
        public readonly string $typeBaseUri = '',
        public readonly bool $includeInstance = true,
        public readonly bool $includeTimestamp = false
    ) {
        if ($typeBaseUri !== '') {
            try {
                new ProblemDetail(500, $typeBaseUri . 'not-found');
            } catch (\InvalidArgumentException) {
                throw new InvalidSyntaxException(
                    self::PREFIX . 'typeBaseUri must be an absolute URI, e.g. "https://errors.example.com/problems/"'
                )
                    ->withWinterErrorCode(WebError::INVALID_PROBLEM_DETAILS_CONFIG);
            }
        }
    }

    /** @throws InvalidSyntaxException on an invalid typeBaseUri */
    public static function fromProperties(PropertyContext $props): self {
        return new self(
            (bool)$props->getBool(self::PREFIX . 'enabled', false),
            trim((string)$props->getStr(self::PREFIX . 'typeBaseUri', '')),
            (bool)$props->getBool(self::PREFIX . 'includeInstance', true),
            (bool)$props->getBool(self::PREFIX . 'includeTimestamp', false)
        );
    }

    /** @throws InvalidSyntaxException on an invalid typeBaseUri */
    public static function fromApplicationContext(ApplicationContext $ctx): self {
        return new self(
            (bool)$ctx->getPropertyBool(self::PREFIX . 'enabled', false),
            trim((string)$ctx->getPropertyStr(self::PREFIX . 'typeBaseUri', '')),
            (bool)$ctx->getPropertyBool(self::PREFIX . 'includeInstance', true),
            (bool)$ctx->getPropertyBool(self::PREFIX . 'includeTimestamp', false)
        );
    }

    /** The type URI of a framework problem: base + slug, or about:blank without a base. */
    public function typeFor(string $slug): string {
        return $this->typeBaseUri === '' ? ProblemDetail::ABOUT_BLANK : $this->typeBaseUri . $slug;
    }
}
