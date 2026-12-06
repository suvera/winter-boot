<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp\module;

use Attribute;
use dev\winterframework\stereotype\RequiresModuleStereoType;

/** A plain attribute that needs HookModule (doc 06 C6 b). */
#[Attribute(Attribute::TARGET_METHOD)]
final class NeedsHookModule implements RequiresModuleStereoType {
    public static function requiredModule(): string {
        return HookModule::class;
    }
}
