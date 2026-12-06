<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\inherit;

use winterBootTests\fixtures\stereoguard\attr\GuardAttr;

/** No class attribute, but abstract: its subclass bean carries the attribute. */
abstract class GuardedBase {
    #[GuardAttr]
    public function secret(): string {
        return 'base';
    }
}
