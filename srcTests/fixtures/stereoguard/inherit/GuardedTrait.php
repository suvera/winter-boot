<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\inherit;

use winterBootTests\fixtures\stereoguard\attr\GuardAttr;

trait GuardedTrait {
    #[GuardAttr]
    public function traitSecret(): string {
        return 'trait';
    }
}
