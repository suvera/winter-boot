<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\unmapped;

use dev\winterframework\stereotype\RestController;
use winterBootTests\fixtures\stereoguard\attr\GuardAttr;

#[RestController]
class UnmappedController {
    #[GuardAttr]
    public function helper(): string {
        return 'x';
    }
}
