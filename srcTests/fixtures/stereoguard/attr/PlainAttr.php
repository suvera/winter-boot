<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\attr;

use Attribute;

/** An ordinary attribute: still ignored on a non-bean. */
#[Attribute(Attribute::TARGET_METHOD)]
final class PlainAttr {
}
