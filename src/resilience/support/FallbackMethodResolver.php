<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\support;

use dev\winterframework\exception\AnnotationException;
use dev\winterframework\resilience\stereotype\Recover;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use Throwable;
use dev\winterframework\exception\code\RetryError;

/**
 * Finds the #[Recover] methods that can stand in for a retried method
 * (2.4+; doc 07's fallbacks reuse it). Pure reflection, run at boot.
 *
 * A candidate is a #[Recover] method of the bean class whose first
 * parameter is a Throwable type and whose other parameters are absent or
 * match the retried method's (same count, each accepting the retried
 * type), and whose return type is compatible. Two candidates for the same
 * exception type are ambiguous. At runtime the most specific type wins.
 */
final class FallbackMethodResolver {

    private function __construct() {
    }

    /**
     * @return array<string, ReflectionMethod> exception class => recover method
     * @throws AnnotationException
     */
    public static function candidates(string $beanClass, ReflectionMethod $retried, string $explicit = ''): array {
        $class = new ReflectionClass($beanClass);
        $where = $beanClass . '::' . $retried->getName();
        if ($explicit !== '') {
            if (!$class->hasMethod($explicit)) {
                throw new AnnotationException('#[Retryable(recover: "' . $explicit . '")] names no method of '
                    . $beanClass . ' (' . $where . ')')
                    ->withWinterErrorCode(RetryError::INVALID_RECOVER);
            }
            $m = $class->getMethod($explicit);
            if ($m->getAttributes(Recover::class) === []) {
                throw new AnnotationException('Recover method ' . $beanClass . '::' . $explicit
                    . ' must carry #[Recover] (' . $where . ')')
                    ->withWinterErrorCode(RetryError::INVALID_RECOVER);
            }
            Recover::check($m);
            $why = self::mismatch($m, $retried);
            if ($why !== null) {
                throw new AnnotationException('Recover method ' . $beanClass . '::' . $explicit
                    . ' does not match ' . $where . ': ' . $why)
                    ->withWinterErrorCode(RetryError::INVALID_RECOVER);
            }
            return [self::exceptionType($m) => $m];
        }

        $found = [];
        foreach ($class->getMethods() as $m) {
            if ($m->getAttributes(Recover::class) === [] || $m->getName() === $retried->getName()) {
                continue;
            }
            Recover::check($m);
            if (self::mismatch($m, $retried) !== null) {
                continue;
            }
            $type = self::exceptionType($m);
            if (isset($found[$type])) {
                throw new AnnotationException('Ambiguous #[Recover] methods for ' . $where . ': '
                    . $found[$type]->getName() . ' and ' . $m->getName() . ' both take ' . $type)
                    ->withWinterErrorCode(RetryError::INVALID_RECOVER);
            }
            $found[$type] = $m;
        }
        return $found;
    }

    /**
     * The most specific candidate for a thrown exception, or null.
     *
     * @param array<string, ReflectionMethod> $candidates
     */
    public static function select(array $candidates, Throwable $t): ?ReflectionMethod {
        $best = null;
        $bestType = null;
        foreach ($candidates as $type => $m) {
            if (!$t instanceof $type) {
                continue;
            }
            if ($bestType === null || is_a($type, $bestType, true)) {
                $best = $m;
                $bestType = $type;
            }
        }
        return $best;
    }

    /** Arguments for a recover call: the exception, then the original ones when declared. */
    public static function arguments(ReflectionMethod $m, Throwable $t, array $args): array {
        return $m->getNumberOfParameters() > 1 ? [$t, ...array_values($args)] : [$t];
    }

    private static function exceptionType(ReflectionMethod $m): string {
        /** @var ReflectionNamedType $type */
        $type = $m->getParameters()[0]->getType();
        return ltrim($type->getName(), '\\');
    }

    /** Why a recover method cannot stand in for the retried one; null when it can. */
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
