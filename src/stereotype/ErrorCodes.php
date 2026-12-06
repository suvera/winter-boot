<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype;

use Attribute;

/**
 * Marks an application ErrorCode enum (2.4+). Scanned enums carrying it are
 * registered in the ErrorCodeCatalog at boot, after the modules' own enums,
 * so a duplicate or malformed code fails startup.
 *
 *     #[ErrorCodes]
 *     enum ShopError: string implements ErrorCode { ... }
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class ErrorCodes implements StereoType {

    public function init(object $ref): void {
        // A marker only: the catalog validates the enum at boot.
    }
}
