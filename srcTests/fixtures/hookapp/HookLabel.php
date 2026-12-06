<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use Attribute;
use dev\winterframework\stereotype\StereoType;
use dev\winterframework\stereotype\StereoTyped;

/**
 * A custom #[StereoTyped] attribute whose constructor needs an argument. The
 * scanner finds the class through #[StereoTyped]; it is an attribute
 * definition, never a bean, so boot must not try to autowire its constructor.
 */
#[StereoTyped]
#[Attribute(Attribute::TARGET_METHOD)]
final class HookLabel implements StereoType {
    public function __construct(public string $label) {
    }

    public function init(object $ref): void {
    }
}
