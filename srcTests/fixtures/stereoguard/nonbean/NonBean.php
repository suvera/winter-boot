<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\nonbean;

use winterBootTests\fixtures\stereoguard\attr\GuardAttr;

/** No #[Service]: never a bean, so #[GuardAttr] would never run. */
class NonBean {
    #[GuardAttr]
    public function secret(): string {
        return 'x';
    }
}
