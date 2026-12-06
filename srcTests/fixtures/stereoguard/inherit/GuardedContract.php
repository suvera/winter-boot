<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\inherit;

use winterBootTests\fixtures\stereoguard\attr\GuardAttr;

interface GuardedContract {
    #[GuardAttr]
    public function contract(): string;
}
