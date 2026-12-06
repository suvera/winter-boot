<?php

declare(strict_types=1);

namespace dev\winterframework\stereotype\aop;

/**
 * Marker for a method attribute that only works on a bean method (2.4+),
 * such as a security check. Boot fails, instead of silently ignoring the
 * attribute, when it sits on a method of a class the scanner does not
 * register as a bean (no `#[Service]`, `#[Component]`, `#[RestController]`,
 * ...), or on a `#[RestController]` method without a request mapping.
 */
interface RequiresBeanStereoType {
}
