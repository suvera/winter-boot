<?php
declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\exception\code\AppError;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\telemetry\web\OpenTelemetryWebInterceptor;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\problem\ErrorResponse;
use Throwable;

/**
 * Which code an error body carries (2.4+, doc 15 §6.3):
 *  - 4xx: the exception's specific code; an uncoded application exception
 *    gets WINTER-APP-0000 (one WARNING per class);
 *  - a deliberate 5xx (code marked client-visible, or a ResilienceRejection):
 *    its own code;
 *  - a 5xx HttpRestException raised by the application: its code (or
 *    WINTER-APP-0000) plus an incidentId;
 *  - any other 5xx: WINTER-WEB-0500 plus an incidentId. The specific code,
 *    which names an internal subsystem, goes to the ERROR log with the id.
 */
final class ErrorCodeBody {
    use Wlf4p;

    private const MAX_WARNED = 256;

    /** @var array<string, true> uncoded application classes already warned about (bounded) */
    private static array $warned = [];

    private function __construct(
        public readonly string $code,
        public readonly ?string $incidentId,
        /** The code a 5xx collapsed from, for the log; null when not collapsed. */
        public readonly ?string $internalCode,
        /** True for a 4xx or a deliberate 5xx: the message may be shown. */
        public readonly bool $clientVisible,
    ) {
    }

    /** @param bool $log false when the body carries no incident id (includeCode off): no orphan incident line */
    public static function resolve(int $status, ?Throwable $t, ?HttpRequest $request = null, bool $log = true): self {
        if ($t instanceof ErrorResponse) {
            // Developer-built: its own "code" property, else WINTER-APP-0000; never an incident id.
            $own = $t->getBody()->getProperties()['code'] ?? null;
            return new self(is_string($own) && $own !== '' ? $own : AppError::UNCODED->value, null, null, true);
        }
        if ($status < 500) {
            return new self($t === null ? self::byStatus($status)->value : self::specific($t), null, null, true);
        }
        if ($t instanceof ResilienceRejection || ($t instanceof CodedException && $t->getWinterErrorCode()->isClientVisible())) {
            return new self(ErrorCodes::codeOf($t), null, null, true);
        }
        $incident = self::incidentId($request);
        if ($t instanceof HttpRestException && self::raisedByApplication($t)) {
            return new self(self::specific($t), $incident, null, false);
        }
        $internal = $t === null ? null : ErrorCodes::codeOf($t);
        $log && self::logError('[' . ($internal ?? WebError::INTERNAL->value) . '] incident=' . $incident
            . ($t !== null ? ' ' . get_class($t) : ''));
        return new self(WebError::INTERNAL->value, $incident, $internal, false);
    }

    /**
     * The code a client may see for $t: its own specific code, or
     * WINTER-APP-0000 when it has none (one WARNING per class).
     */
    public static function specificCode(Throwable $t): string {
        return self::specific($t);
    }

    /** The exception's code; an unspecific one (an uncoded application exception) becomes WINTER-APP-0000. */
    private static function specific(Throwable $t): string {
        $code = ErrorCodes::of($t);
        if (!ErrorCodes::isUnspecific($code)) {
            return (string)$code->value;
        }
        $class = get_class($t);
        if (!isset(self::$warned[$class]) && count(self::$warned) < self::MAX_WARNED) {
            self::$warned[$class] = true;
            self::logWarning('Error response for ' . $class . ' has no specific error code; answering '
                . AppError::UNCODED->value . ' (give the exception a code with withWinterErrorCode() or DEFAULT_ERROR_CODE)');
        }
        return AppError::UNCODED->value;
    }

    private static function byStatus(int $status): ErrorCode {
        return match ($status) {
            404 => WebError::NOT_FOUND,
            405 => WebError::METHOD_NOT_ALLOWED,
            415 => WebError::UNSUPPORTED_MEDIA_TYPE,
            401 => WebError::UNAUTHORIZED_DEFAULT,
            400 => WebError::BAD_REQUEST,
            default => WebError::UNCLASSIFIED,
        };
    }

    /**
     * An application class, or a framework class carrying no framework code
     * (`new HttpRestException(503, 'Under maintenance')`, or one coded with
     * an application code).
     */
    private static function raisedByApplication(Throwable $t): bool {
        $code = ErrorCodes::of($t);
        return !str_starts_with(get_class($t), 'dev\\winterframework\\')
            || ErrorCodes::isUnspecific($code)
            || !ErrorCodes::isFrameworkCode((string)$code->value);
    }

    /** The OpenTelemetry trace id of the request when there is one, else 16 random hex digits. */
    public static function incidentId(?HttpRequest $request): string {
        $span = $request?->getAttribute(OpenTelemetryWebInterceptor::SPAN_ATTRIBUTE);
        if (is_object($span) && method_exists($span, 'getContext')) {
            $ctx = $span->getContext();
            $id = is_object($ctx) && method_exists($ctx, 'getTraceId') ? (string)$ctx->getTraceId() : '';
            if (preg_match('/^[0-9a-f]{32}$/D', $id) === 1 && $id !== str_repeat('0', 32)) {
                return $id;
            }
        }
        return bin2hex(random_bytes(8));
    }
}
