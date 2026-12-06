<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\unknown;

use dev\winterframework\stereotype\Service;
use winterBootTests\fixtures\stereoguard\attr\BrokenAttr;

#[Service]
class UnknownAttrService {
    #[\winterBootTests\fixtures\stereoguard\nowhere\NoSuchAttr]
    #[BrokenAttr]
    public function x(): void {
    }
}
