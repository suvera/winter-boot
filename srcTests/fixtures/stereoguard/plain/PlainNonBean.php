<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\plain;

use winterBootTests\fixtures\stereoguard\attr\PlainAttr;

class PlainNonBean {
    #[PlainAttr]
    #[\Deprecated]
    public function x(): void {
    }
}
