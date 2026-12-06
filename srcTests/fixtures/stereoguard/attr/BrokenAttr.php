<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\attr;

use Attribute;

/** Extends a class that does not exist (an optional dependency not installed): loading it fails. */
#[Attribute(Attribute::TARGET_METHOD)]
final class BrokenAttr extends \winterBootTests\fixtures\stereoguard\missing\MissingBase {
}
