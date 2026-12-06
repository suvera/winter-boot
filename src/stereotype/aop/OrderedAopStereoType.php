<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\aop;

/**
 * An AOP attribute with an explicit begin order (2.4+).
 *
 * Aspects of one method begin in ascending order: lower begins first, and
 * equal orders keep the attribute declaration order. Plain AopStereoType
 * attributes count as order 0, so every existing aspect (#[Transactional],
 * #[Lockable], #[Cacheable], app guards) keeps its declaration order.
 *
 * The framework order table: security -1000, #[Retryable] -500,
 * #[CircuitBreaker] -400, #[RateLimited] -300, #[ConcurrencyLimit] -200,
 * #[Validated] -100, everything else 0.
 */
interface OrderedAopStereoType extends AopStereoType {

    public function getOrder(): int;

}
