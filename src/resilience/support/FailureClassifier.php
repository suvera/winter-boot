<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\support;

use dev\winterframework\ai\exception\AiException;

use dev\winterframework\core\aop\ex\AopException;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\concurrent\ConcurrencyLimitExceededException;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\util\concurrent\CancelledException;
use dev\winterframework\validation\MethodConstraintViolationException;
use dev\winterframework\web\client\HttpClientErrorException;
use dev\winterframework\web\client\HttpServerErrorException;
use dev\winterframework\web\client\HttpStatusCodeException;
use Throwable;

/**
 * Which failures may be retried (2.4+). Pure and static; shared by retry
 * and, later, the circuit breaker and HTTP clients.
 *
 * Never retried: \Error and CancelledException (not overridable); 4xx
 * HttpRestExceptions; remote 4xx except 408/429; remote 5xx except
 * 502/503/504; validation, security and resilience rejections; AOP
 * errors. A built-in entry C is re-enabled only when some retryOn entry R
 * is C or a subclass of C and the failure is an instance of R, so a broad
 * retryOn (\Exception) never makes a client error retryable.
 */
final class FailureClassifier {

    // Classes of later designs, matched by name so this works before they exist.
    public const ACCESS_DENIED = 'dev\\winterframework\\security\\core\\exception\\AccessDeniedException';
    public const AUTHENTICATION_REQUIRED = 'dev\\winterframework\\security\\core\\exception\\AuthenticationRequiredException';
    public const CALL_NOT_PERMITTED = 'dev\\winterframework\\resilience\\circuitbreaker\\CallNotPermittedException';
    public const RATE_LIMIT_EXCEEDED = 'dev\\winterframework\\resilience\\ratelimit\\RateLimitExceededException';

    /** Built-in never-retry entries listed by class (besides the HTTP status rules). */
    public const NEVER_RETRY_CLASSES = [
        MethodConstraintViolationException::class,
        self::ACCESS_DENIED,
        self::AUTHENTICATION_REQUIRED,
        ConcurrencyLimitExceededException::class,
        self::CALL_NOT_PERMITTED,
        self::RATE_LIMIT_EXCEEDED,
        ResilienceRejection::class,
        AopException::class,
    ];

    private const RETRYABLE_REMOTE = [408, 429, 502, 503, 504];

    private function __construct() {
    }

    /** \Error (TypeError, ...) and CancelledException: never retried, no setting changes that. */
    public static function isNeverOverridable(Throwable $t): bool {
        return $t instanceof \Error || $t instanceof CancelledException;
    }

    /** The class-name form of isNeverOverridable(), for boot validation of retryOn lists. */
    public static function isNeverOverridableClass(string $class): bool {
        return is_a($class, \Error::class, true) || is_a($class, CancelledException::class, true);
    }

    /** A 4xx HttpRestException (validation, security, any client error). */
    public static function isClientError(Throwable $t): bool {
        if (!$t instanceof HttpRestException) {
            return false;
        }
        $code = $t->getStatus()->getValue();
        return $code >= 400 && $code < 500;
    }

    /** A remote 4xx from RestTemplate, except 408 and 429 (which may be retried). */
    public static function isRemoteClientError(Throwable $t): bool {
        return $t instanceof HttpClientErrorException && !in_array($t->getStatusCode(), [408, 429], true);
    }

    /** True exactly for 408, 429, 502, 503 and 504. */
    public static function isRetryableRemoteStatus(int $status): bool {
        return in_array($status, self::RETRYABLE_REMOTE, true);
    }

    /**
     * The remote Retry-After of a failure, in ms (seconds or HTTP-date,
     * header name case-insensitive), at most $capMs; null when absent.
     */
    public static function retryAfterMs(Throwable $t, int $capMs = PHP_INT_MAX, ?int $now = null): ?int {
        if ($t instanceof AiException && $t->getPrevious() instanceof HttpStatusCodeException) {
            // 2.4+: an AI provider failure keeps the HTTP failure as its cause.
            $t = $t->getPrevious();
        }
        if (!$t instanceof HttpStatusCodeException) {
            return null;
        }
        $value = null;
        foreach ($t->getResponseHeaders() as $name => $values) {
            if (strcasecmp((string)$name, 'Retry-After') === 0) {
                $value = is_array($values) ? (string)($values[0] ?? '') : (string)$values;
                break;
            }
        }
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^\d{1,9}$/D', $value)) {
            $ms = (int)$value * 1000;
        } else {
            $ts = strtotime($value);
            if ($ts === false) {
                return null;
            }
            $ms = max(0, ($ts - ($now ?? time())) * 1000);
        }
        return min($ms, max(0, $capMs));
    }

    /**
     * Whether a failure is on the built-in never-retry list and not
     * re-enabled by naming its entry (or a subclass of it) in $retryOn.
     *
     * @param string[] $retryOn
     */
    public static function isNeverRetry(Throwable $t, array $retryOn = []): bool {
        $matched = [];
        if (self::isClientError($t)) {
            $matched[] = HttpRestException::class;
        }
        if (self::isRemoteClientError($t)) {
            $matched[] = HttpClientErrorException::class;
        }
        if ($t instanceof HttpServerErrorException && !self::isRetryableRemoteStatus($t->getStatusCode())) {
            $matched[] = HttpServerErrorException::class;
        }
        foreach (self::NEVER_RETRY_CLASSES as $class) {
            if (is_a($t, $class)) {
                $matched[] = $class;
            }
        }
        foreach ($matched as $entry) {
            $reenabled = false;
            foreach ($retryOn as $r) {
                if (is_a($r, $entry, true) && $t instanceof $r) {
                    $reenabled = true;
                    break;
                }
            }
            if (!$reenabled) {
                return true;
            }
        }
        return false;
    }
}
