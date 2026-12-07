<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider;

use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\exception\AiException;
use dev\winterframework\ai\exception\AiProviderException;

/**
 * Builds one ChatResponse from a provider's streamed events. Text goes to
 * $onText as it arrives; tool-call arguments are buffered (capped) and
 * decoded at the end of their block. A provider error event is kept as
 * failure() and stops reading: callbacks never throw into the transport.
 */
abstract class StreamAssembler {
    /** Tool-call arguments per call, as sent by the model. */
    public const MAX_TOOL_INPUT_BYTES = 1048576;
    /** Text of one response. */
    public const MAX_TEXT_BYTES = 4194304;

    protected bool $output = false;
    protected bool $complete = false;
    protected int $textBytes = 0;
    protected ?AiException $failure = null;

    /** @return bool false stops reading the stream */
    abstract public function accept(mixed $item, callable $onText): bool;

    abstract public function response(bool $cancelled): ChatResponse;

    public function hasOutput(): bool {
        return $this->output;
    }

    public function isComplete(): bool {
        return $this->complete;
    }

    public function failure(): ?AiException {
        return $this->failure;
    }

    protected function text(string $text, callable $onText): bool {
        if ($text === '') {
            return true;
        }
        $this->textBytes += strlen($text);
        if ($this->textBytes > self::MAX_TEXT_BYTES) {
            $this->failure = AiProviderException::of(AiProviderException::ERROR);
            return false;
        }
        $this->output = true;
        $onText($text);
        return true;
    }

    /** Strict decode of a tool-call argument buffer; null when not a JSON object. */
    public static function decodeArguments(string $json, bool $overflow): ?array {
        if ($overflow) {
            return null;
        }
        if (trim($json) === '') {
            return [];
        }
        try {
            $value = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }
        return $value;
    }
}
