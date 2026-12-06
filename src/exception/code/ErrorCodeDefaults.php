<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Defaults for ErrorCode enums: no title, not client-visible. */
trait ErrorCodeDefaults {

    public function title(): ?string {
        return null;
    }

    public function isClientVisible(): bool {
        return false;
    }
}
