<?php
declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\core\context\PropertyContext;

/**
 * winter.web.error.* (2.4+): whether framework error bodies (legacy JSON,
 * problem+json, MCP JSON-RPC) carry the error "code" and, on unexpected
 * 5xx, an "incidentId". Immutable.
 */
final class ErrorBodyConfig {
    public function __construct(
        public readonly bool $includeCode = true,
        /** 2.4+: set when winter.i18n.enabled is true. */
        public readonly ?ErrorLocalizer $localizer = null,
    ) {
    }

    public static function fromProperties(PropertyContext $p, ?ErrorLocalizer $localizer = null): self {
        return new self($p->getBool('winter.web.error.includeCode', true), $localizer);
    }

    /** $config's switch, or the process-wide one (an error controller built without config). */
    public static function includeCode(?self $config): bool {
        return $config?->includeCode ?? \dev\winterframework\exception\code\ErrorCodeSettings::includeCode();
    }
}
