<?php

declare(strict_types=1);

namespace dev\winterframework\stereotype;

/**
 * Implemented by an attribute class that only works when its module is
 * loaded (2.4+). When a scanned class or method carries such an attribute
 * and {@see requiredModule()} is not an enabled entry of `modules:`, boot
 * fails: the module's namespace is not scanned, so the attribute would be
 * ignored. `winter.stereotypes.allowInert: [<module class>]` turns the
 * failure into a WARN, and is honoured only in a `dev` or `test` boot
 * profile.
 */
interface RequiresModuleStereoType {

    /** The module class (as listed under `modules:`) the attribute needs. */
    public static function requiredModule(): string;
}
