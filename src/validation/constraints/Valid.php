<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;

/**
 * Cascade: validate the object (or each object element of a list) held by
 * this property or parameter. Without it nested objects are not validated. (2.4+)
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class Valid {
    public function __construct() {
    }
}
