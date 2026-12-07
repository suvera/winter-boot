<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\AiError;

/** One message of a conversation (2.4+). Immutable. */
final class Message {
    /** @param list<ContentPart> $parts */
    public function __construct(
        public readonly Role $role,
        public readonly array $parts,
    ) {
        foreach ($parts as $p) {
            if (!$p instanceof ContentPart) {
                throw new WinterInvalidArgumentException('Message parts must be ContentPart instances')
                    ->withWinterErrorCode(AiError::INVALID_USE);
            }
        }
    }

    public static function user(string $text): self {
        return new self(Role::User, [new TextPart($text)]);
    }

    public static function assistant(string $text): self {
        return new self(Role::Assistant, [new TextPart($text)]);
    }

    /** All text parts, concatenated. */
    public function text(): string {
        $out = '';
        foreach ($this->parts as $p) {
            if ($p instanceof TextPart) {
                $out .= $p->text;
            }
        }
        return $out;
    }

    /** @return list<ToolCallPart> */
    public function toolCalls(): array {
        return array_values(array_filter($this->parts, static fn($p) => $p instanceof ToolCallPart));
    }

    /** @return list<ToolResultPart> */
    public function toolResults(): array {
        return array_values(array_filter($this->parts, static fn($p) => $p instanceof ToolResultPart));
    }
}
