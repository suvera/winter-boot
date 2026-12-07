<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\stereotype\Service;

#[Service]
class EagerProbe {
    public static int $built = 0;

    public function __construct() {
        self::$built++;
    }
}
