<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

final class TextPart implements ContentPart {
    public function __construct(public readonly string $text) {
    }
}
