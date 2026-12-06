<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use Attribute;
use dev\winterframework\validation\ConstraintContext;
use dev\winterframework\validation\constraints\AbstractConstraint;

/** Custom constraint that yields (Co::sleep) before deciding: "bad*" is rejected. */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class SlowAvailable extends AbstractConstraint {
    public function __construct(string $message = 'is not available', array $groups = []) {
        parent::__construct($message, $groups);
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        \Swoole\Coroutine::sleep(0.01);
        return !is_string($value) || !str_starts_with($value, 'bad');
    }

    public function getCode(): string {
        return 'SlowAvailable';
    }
}
