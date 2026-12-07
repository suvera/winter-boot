<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

use Throwable;

/** Pure helpers to resolve and check error codes (2.4+). */
final class ErrorCodes {
    public const MAX_ARGS = 8;
    public const MAX_ARG_LENGTH = 200;

    /**
     * A CodedException → its code; any other throwable (PDOException, an
     * engine TypeError, an application exception) → CoreError::FOREIGN.
     */
    public static function of(Throwable $t): ErrorCode {
        return $t instanceof CodedException ? $t->getWinterErrorCode() : CoreError::FOREIGN;
    }

    /** of($t)->value, for log lines. */
    public static function codeOf(Throwable $t): string {
        return (string)self::of($t)->value;
    }

    /**
     * The class default of a throwable class without instantiating it, or
     * null when the class is not a CodedException.
     */
    public static function defaultOf(string $class): ?ErrorCode {
        if (!is_a($class, CodedException::class, true)) {
            return null;
        }
        $ref = new \ReflectionClass($class);
        if (!$ref->hasConstant('DEFAULT_ERROR_CODE')) {
            return null;
        }
        $code = $ref->getConstant('DEFAULT_ERROR_CODE');
        return $code instanceof ErrorCode ? $code : null;
    }

    /** The {method} template arg (2.4+): a standard method, else "OTHER"; never other request text. */
    public static function methodArg(string $method): string {
        $m = strtoupper($method);
        return in_array($m, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE', 'CONNECT'], true) ? $m : 'OTHER';
    }

    /** The {path} template arg (2.4+): an already sanitized path, control characters stripped, at most 200 characters. */
    public static function pathArg(string $sanitizedPath): string {
        $p = '/' . ltrim((string)preg_replace('/[\x00-\x1F\x7F]/', '', $sanitizedPath), '/');
        return mb_strlen($p, 'UTF-8') > self::MAX_ARG_LENGTH ? mb_substr($p, 0, self::MAX_ARG_LENGTH, 'UTF-8') : $p;
    }

    public static function isFrameworkCode(string $code): bool {
        return preg_match(ErrorArea::FRAMEWORK_CODE, $code) === 1;
    }

    public static function isAppCode(string $code): bool {
        return preg_match(ErrorArea::APP_CODE, $code) === 1;
    }

    /** The area of a code: AREA in WINTER-AREA-NNNN, else the first segment. */
    public static function areaOf(string $code): string {
        if (preg_match(ErrorArea::FRAMEWORK_CODE, $code, $m) === 1) {
            return $m[1];
        }
        return explode('-', $code, 2)[0];
    }

    /** True for an area's reserved "unclassified" code (…-0000) and for WINTER-CORE-0001. */
    public static function isUnspecific(ErrorCode $code): bool {
        return str_ends_with((string)$code->value, '-0000') || $code === CoreError::FOREIGN;
    }

    /**
     * Template args: string keys and scalar values only, control characters
     * stripped, strings capped at 200 characters, at most 8 args. Anything
     * else is dropped.
     *
     * @return array<string, string|int|float|bool>
     */
    public static function sanitizeArgs(array $args): array {
        $out = [];
        foreach ($args as $k => $v) {
            if (count($out) >= self::MAX_ARGS) {
                break;
            }
            if (!is_string($k) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/', $k) !== 1) {
                continue;
            }
            if (is_string($v)) {
                $v = (string)preg_replace('/[\x00-\x1F\x7F]/u', '', $v);
                if (mb_strlen($v) > self::MAX_ARG_LENGTH) {
                    $v = mb_substr($v, 0, self::MAX_ARG_LENGTH);
                }
            } else if (!is_int($v) && !is_float($v) && !is_bool($v)) {
                continue;
            }
            $out[$k] = $v;
        }
        return $out;
    }
}
