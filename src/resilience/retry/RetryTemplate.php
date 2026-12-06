<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Component;

/**
 * Programmatic retries (2.4+). The framework bean uses the default policy
 * (winter.resilience.retry.default.*) and the discovered RetryListener
 * beans; RetryTemplate::create() works without a container.
 */
#[Component]
class RetryTemplate {
    #[Autowired]
    private ApplicationContext $appCtx;

    private ?RetryPolicy $defaultPolicy = null;
    /** @var RetryListener[] */
    private array $listeners = [];
    private ?RetryExecutor $executor = null;
    private bool $standalone = false;

    public function __construct() {
    }

    /** A plain-code instance (tests, CLI scripts): no container needed. */
    public static function create(?RetryPolicy $defaultPolicy = null, RetryListener ...$listeners): self {
        $t = new self();
        $t->standalone = true;
        $t->defaultPolicy = $defaultPolicy;
        $t->listeners = $listeners;
        return $t;
    }

    /**
     * Runs $work until it returns or the policy says stop. Throws the last
     * failure unchanged unless $wrapFailures is true, then RetryException.
     *
     * @template T
     * @param callable(RetryContext): T $work
     * @return T
     */
    public function execute(
        callable $work,
        ?RetryPolicy $policy = null,
        string $name = 'retryTemplate',
        bool $wrapFailures = false
    ): mixed {
        $registry = $this->registry();
        $policy ??= $this->defaultPolicy ?? $registry?->defaultPolicy() ?? RetryPolicy::builder()->build();
        $listeners = array_merge($registry?->listeners() ?? [], $this->listeners);
        $enabled = $registry?->isEnabled() ?? true;
        if (!$enabled) {
            $policy = new RetryPolicy(1, $policy->backOff(), $policy->maxBackoffMs(), $policy->retryOn(),
                $policy->noRetryOn(), $policy->maxElapsedMs());
        }
        return $this->executor()->run($name, $policy, $work, null, $listeners, $wrapFailures);
    }

    public function addListener(RetryListener $l): void {
        $this->listeners[] = $l;
    }

    /** @internal tests: inject an executor (e.g. with a recording sleeper) */
    public function setExecutor(RetryExecutor $executor): void {
        $this->executor = $executor;
    }

    private function executor(): RetryExecutor {
        return $this->executor ??= ($this->registry()?->executor() ?? new RetryExecutor());
    }

    private function registry(): ?RetryPolicyRegistry {
        if ($this->standalone || !isset($this->appCtx)) {
            return null;
        }
        return RetryPolicyRegistry::of($this->appCtx);
    }
}
