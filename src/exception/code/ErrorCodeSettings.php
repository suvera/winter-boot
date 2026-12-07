<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * Process-wide error-code switches (2.4+), set once at boot before the
 * server forks and never per request:
 *  - winter.web.error.includeCode: error bodies carry "code" (and
 *    "incidentId" on unexpected 5xx);
 *  - winter.logging.errorCodePrefix: exception log lines start with "[<code>] ".
 * Both default to true. Static so that helpers apps call directly
 * (ResponseEntity::getUnauthorizedBody(), Wlf4p::logException()) follow them.
 */
final class ErrorCodeSettings {
    private static bool $includeCode = true;
    private static bool $logPrefix = true;

    public static function configure(bool $includeCode, bool $logPrefix): void {
        self::$includeCode = $includeCode;
        self::$logPrefix = $logPrefix;
    }

    public static function includeCode(): bool {
        return self::$includeCode;
    }

    public static function logPrefix(): bool {
        return self::$logPrefix;
    }
}
