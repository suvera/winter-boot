<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\modapp;

use dev\winterframework\stereotype\Service;
use winterBootTests\fixtures\stereoguard\attr\GuardAttr;

#[Service]
class GuardedService {
    #[GuardAttr]
    public function secret(): string {
        return 'x';
    }
}
