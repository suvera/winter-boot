<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\support;

use dev\winterframework\exception\AnnotationException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use Throwable;
use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\code\RetryError;

/**
 * Resolves and checks the fallback method named by
 * #[Retryable(fallbackMethod: 'name')] (2.4+; doc 07's fallbacks reuse it).
 * Pure reflection, run at startup.
 *
 * The fallback is a public or protected, non-static method of the bean class
 * (inherited ones included). Its first parameter is a Throwable type; the
 * others are absent or exactly the retried method's (same count, each
 * accepting the retried type), and its return type is compatible. It runs
 * only for exceptions of its first parameter's type.
 */
final class FallbackMethodResolver {

    private function __construct() {
    }

    /**
     * The checked fallback method, or null when none is named.
     *
     * @throws AnnotationException when the name is set but the method is missing or does not fit
     */
    public static function resolve(string $beanClass, ReflectionMethod $retried, string $fallbackMethod,
                                   string $attribute = 'Retryable', ?ErrorCode $code = null): ?ReflectionMethod {
        if ($fallbackMethod === '') {
            return null;
        }
        $code ??= RetryError::INVALID_RECOVER;
        $where = '#[' . $attribute . '(fallbackMethod: \'' . $fallbackMethod . '\')] on ' . $beanClass . '::'
            . $retried->getName() . '()';
        $class = new ReflectionClass($beanClass);
        if (!$class->hasMethod($fallbackMethod)) {
            throw self::invalid($code, $where . ': ' . $beanClass . ' has no method ' . $fallbackMethod . '()');
        }
        $m = $class->getMethod($fallbackMethod);
        if (strcasecmp($m->getName(), $retried->getName()) === 0) {
            throw self::invalid($code, $where . ': a method cannot be its own fallback');
        }
        if ($m->isStatic() || $m->isPrivate() || $m->isAbstract() || $m->isConstructor()) {
            throw self::invalid($code, $where . ': the fallback must be a public or protected, non-static method');
        }
        $first = $m->getParameters()[0] ?? null;
        $type = $first?->getType();
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            throw self::invalid($code, $where . ': the first parameter of ' . $fallbackMethod
                . '() must be one Throwable class, not ' . $type . '; use a common parent class');
        }
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()
            || !is_a($type->getName(), Throwable::class, true)) {
            throw self::invalid($code, $where . ': the first parameter of ' . $fallbackMethod
                . '() must be typed Throwable or a subclass');
        }
        $why = self::mismatch($m, $retried);
        if ($why !== null) {
            throw self::invalid($code, $where . ': ' . $fallbackMethod . '() does not fit: ' . $why
                . ' (expected: Throwable $e, then nothing or the same parameters)');
        }
        return $m;
    }

    /** Whether the fallback takes this exception (its first parameter's type). */
    public static function applies(ReflectionMethod $fallback, Throwable $t): bool {
        $type = self::exceptionType($fallback);
        return $t instanceof $type;
    }

    private static function invalid(ErrorCode $code, string $message): AnnotationException {
        // Literal codes, so the throw-site scan sees them.
        return $code === RateError::INVALID_CIRCUIT_BREAKER
            ? new AnnotationException($message)->withWinterErrorCode(RateError::INVALID_CIRCUIT_BREAKER)
            : new AnnotationException($message)->withWinterErrorCode(RetryError::INVALID_RECOVER);
    }

    /**
     * Arguments for a fallback call: the exception, then (when the fallback
     * declares them) the retried method's arguments in its parameter order.
     * Named arguments are mapped to their position, an argument the caller
     * left out takes the retried method's declared default, and the values
     * of a variadic parameter are passed on.
     */
    public static function arguments(ReflectionMethod $m, Throwable $t, array $args, ?ReflectionMethod $retried = null): array {
        if ($m->getNumberOfParameters() <= 1) {
            return [$t];
        }
        if ($retried === null) {
            return [$t, ...array_values($args)];
        }
        $out = [$t];
        foreach ($retried->getParameters() as $p) {
            $pos = $p->getPosition();
            if ($p->isVariadic()) {
                foreach ($args as $k => $v) {
                    if (is_int($k) && $k >= $pos) {
                        $out[] = $v;
                    }
                }
                break;
            }
            if (array_key_exists($pos, $args)) {
                $out[] = $args[$pos];
            } elseif (array_key_exists($p->getName(), $args)) {
                $out[] = $args[$p->getName()];
            } elseif ($p->isDefaultValueAvailable()) {
                $out[] = $p->getDefaultValue();
            } else {
                break;
            }
        }
        return $out;
    }

    private static function exceptionType(ReflectionMethod $m): string {
        /** @var ReflectionNamedType $type */
        $type = $m->getParameters()[0]->getType();
        return ltrim($type->getName(), '\\');
    }

    /** Why a fallback method cannot stand in for the retried one; null when it can. */
    public static function mismatch(ReflectionMethod $recover, ReflectionMethod $retried): ?string {
        $rp = $recover->getParameters();
        $op = $retried->getParameters();
        if (count($rp) > 1) {
            if (count($rp) - 1 !== count($op)) {
                return 'parameter count differs';
            }
            foreach ($op as $i => $p) {
                if (!self::accepts($rp[$i + 1]->getType(), $p->getType())) {
                    return 'parameter $' . $p->getName() . ' has an incompatible type';
                }
                if ($rp[$i + 1]->isVariadic() !== $p->isVariadic()) {
                    return 'parameter $' . $p->getName() . ' must be variadic in both methods or in neither';
                }
            }
        }
        return self::returnCompatible($recover->getReturnType(), $retried->getReturnType())
            ? null : 'incompatible return type';
    }

    /** Whether a parameter of type $cand accepts every value of type $orig (contravariance). */
    private static function accepts(?ReflectionType $cand, ?ReflectionType $orig): bool {
        if ($cand === null || (string)$cand === 'mixed') {
            return true;
        }
        if ($orig === null) {
            return false;
        }
        if (strcasecmp((string)$cand, (string)$orig) === 0) {
            return true;
        }
        if ($cand instanceof ReflectionNamedType && $orig instanceof ReflectionNamedType) {
            if ($orig->allowsNull() && !$cand->allowsNull()) {
                return false;
            }
            if (!$cand->isBuiltin() && !$orig->isBuiltin()) {
                return is_a($orig->getName(), $cand->getName(), true);
            }
            return strcasecmp($cand->getName(), $orig->getName()) === 0;
        }
        return false;
    }

    /** void matches only void; otherwise equal, a subtype, untyped, or a mixed original. */
    private static function returnCompatible(?ReflectionType $cand, ?ReflectionType $orig): bool {
        if ($orig === null) {
            return true;
        }
        $o = (string)$orig;
        if ($cand === null) {
            return $o !== 'void';
        }
        $c = (string)$cand;
        if ($o === 'void' || $c === 'void') {
            return $o === $c;
        }
        if ($o === 'mixed' || strcasecmp($c, $o) === 0) {
            return true;
        }
        if ($cand instanceof ReflectionNamedType && $orig instanceof ReflectionNamedType) {
            if ($cand->allowsNull() && !$orig->allowsNull()) {
                return false;
            }
            if (!$cand->isBuiltin() && !$orig->isBuiltin()) {
                return is_a($cand->getName(), $orig->getName(), true);
            }
            return strcasecmp($cand->getName(), $orig->getName()) === 0;
        }
        return false;
    }
}
