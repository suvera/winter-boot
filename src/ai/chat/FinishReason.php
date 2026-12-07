<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

enum FinishReason: string {
    case Stop = 'stop';
    case ToolCalls = 'tool_calls';
    /** The output hit maxTokens. Tool calls of such a turn never run. */
    case MaxTokens = 'length';
    case Refusal = 'refusal';
    case Cancelled = 'cancelled';
    case Other = 'other';
}
