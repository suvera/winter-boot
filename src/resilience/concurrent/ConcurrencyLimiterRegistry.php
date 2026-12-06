<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\concurrent;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\stereotype\Component;
use dev\winterframework\util\log\Wlf4p;
use Throwable;
use dev\winterframework\exception\code\RetryError;
use dev\winterframework\exception\builtin\WinterOverflowException;

/**
 * Concurrency limiters by name (2.4+), one set per worker process. The
 * limits are resolved at boot by configure(): winter.resilience.
 * concurrencyLimit.limits.<name>, else limitString, else limit. Methods
 * sharing a name must agree on the limit. Programmatic get() is capped at
 * maxLimiters.
 */
#[Component]
final class ConcurrencyLimiterRegistry {
    use Wlf4p;

    public const PREFIX = 'winter.resilience.concurrencyLimit.';

    /** @var array<string, ConcurrencyLimiter> */
    private array $limiters = [];
    /** @var array<string, int> name => resolved limit */
    private array $limits = [];
    /** @var array<string, int> name => limits.<name> override */
    private array $overrides = [];
    private int $maxLimiters = 1024;
    private ?PropertyContext $props = null;

    private static ?self $fallback = null;

    public function __construct() {
    }

    public static function of(?ApplicationContext $appCtx): self {
        try {
            if ($appCtx !== null && $appCtx->hasBeanByClass(self::class)) {
                $reg = $appCtx->beanByClass(self::class);
                if ($reg instanceof self) {
                    return $reg;
                }
            }
        } catch (Throwable) {
            // fall through
        }
        return self::$fallback ??= new self();
    }

    /** @internal tests only */
    public static function resetFallback(): void {
        self::$fallback = null;
    }

    /** @throws AnnotationException */
    public function configure(ClassResources $resources, PropertyContext $props): void {
        $this->props = $props;
        $this->maxLimiters = (int)$props->get(self::PREFIX . 'maxLimiters', 1024);
        $prefix = self::PREFIX . 'limits.';
        $this->overrides = [];
        foreach ($props->getAll() as $key => $val) {
            if (str_starts_with((string)$key, $prefix)) {
                $name = substr((string)$key, strlen($prefix));
                if (!is_numeric($val) || (int)$val < 1) {
                    throw new AnnotationException($key . ' must be an integer >= 1')
                        ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
                }
                $this->overrides[$name] = (int)$val;
            }
        }
        foreach ($resources as $class) {
            /** @var ClassResource $class */
            foreach ($class->getMethods() as $method) {
                /** @var MethodResource $method */
                $stereo = $method->getAttribute(ConcurrencyLimit::class);
                if ($stereo instanceof ConcurrencyLimit) {
                    $where = $class->getClass()->getName() . '::' . $method->getMethod()->getShortName();
                    $this->limitFor($stereo, $where);
                    if ($stereo->waitMs === -1) {
                        self::logWarning('#[ConcurrencyLimit] on ' . $where . ' waits without limit (waitMs: -1)');
                    }
                }
            }
        }
    }

    /**
     * The limit of a declaration, registered under its limiter name.
     *
     * @throws AnnotationException
     */
    public function limitFor(ConcurrencyLimit $stereo, string $where): int {
        $name = $stereo->limiterName() !== '' ? $stereo->limiterName() : $where;
        $limit = $this->overrides[$name] ?? null;
        if ($limit === null && $stereo->limitString !== '') {
            $prop = substr($stereo->limitString, 2, -1);
            $val = $this->props?->get($prop);
            if (!is_numeric($val) || (int)$val < 1) {
                throw new AnnotationException('#[ConcurrencyLimit] on ' . $where . ': property ' . $prop
                    . ' must be an integer >= 1')
                    ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
            }
            $limit = (int)$val;
        }
        $limit ??= $stereo->limit;
        if ($limit < 1) {
            throw new AnnotationException('#[ConcurrencyLimit] on ' . $where . ' needs a limit >= 1')
                ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
        }
        if (!isset($this->overrides[$name]) && isset($this->limits[$name]) && $this->limits[$name] !== $limit) {
            throw new AnnotationException('#[ConcurrencyLimit] name "' . $name . '" is declared with limit '
                . $this->limits[$name] . ' and ' . $limit . ' (' . $where . '); shared limiters need one limit')
                ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
        }
        return $this->limits[$name] = $limit;
    }

    /** The limiter of a declaration (resolved at boot, or now when not configured). */
    public function forStereo(ConcurrencyLimit $stereo, string $where): ConcurrencyLimiter {
        $name = $stereo->limiterName() !== '' ? $stereo->limiterName() : $where;
        if (isset($this->limiters[$name])) {
            return $this->limiters[$name];
        }
        $limit = $this->limits[$name] ?? $this->limitFor($stereo, $where);
        return $this->get($name, $limit);
    }

    /** A limiter by name; created on first use, at most maxLimiters per worker. */
    public function get(string $name, int $limit): ConcurrencyLimiter {
        if (isset($this->limiters[$name])) {
            return $this->limiters[$name];
        }
        if (count($this->limiters) >= $this->maxLimiters) {
            throw new WinterOverflowException('Too many concurrency limiters (max ' . $this->maxLimiters . ')')
                ->withWinterErrorCode(RetryError::LIMITER_CAP_REACHED);
        }
        return $this->limiters[$name] = new ConcurrencyLimiter($name, $limit);
    }

    /** @return array<string, ConcurrencyLimiter> */
    public function all(): array {
        return $this->limiters;
    }
}
