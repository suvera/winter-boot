<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\inherit;

use dev\winterframework\stereotype\Service;

#[Service]
class GuardedChild extends GuardedBase {
    use GuardedTrait;
}
