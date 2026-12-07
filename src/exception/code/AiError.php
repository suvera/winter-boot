<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * Area AI: chat models, the tool loop and provider calls (2.4+). Numbers
 * are never reused or renumbered; gaps are reserved for later phases.
 * Only the "try again later" outcomes are client-visible.
 */
enum AiError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED         = 'WINTER-AI-0000';
    /** The provider answered 429 (the application's quota, never forwarded as 429). */
    case RATE_LIMITED         = 'WINTER-AI-0001';
    /** The provider is overloaded (529 / overloaded_error). */
    case OVERLOADED           = 'WINTER-AI-0002';
    /** 408/502/503/504, a connect error or a timeout before the first byte. */
    case PROVIDER_UNAVAILABLE = 'WINTER-AI-0003';
    /** Any other provider 5xx (not retried). */
    case PROVIDER_ERROR       = 'WINTER-AI-0004';
    /** The stream broke after output had started (not retried). */
    case STREAM_INTERRUPTED   = 'WINTER-AI-0005';
    /** The provider rejected the request (400/404/413/422). */
    case INVALID_REQUEST      = 'WINTER-AI-0010';
    /** The prompt is longer than the model's context window. */
    case CONTEXT_LENGTH       = 'WINTER-AI-0011';
    /** The provider refused the credentials (401/403). */
    case AUTH                 = 'WINTER-AI-0012';
    /** Billing or quota exhausted at the provider (402). */
    case QUOTA                = 'WINTER-AI-0013';
    /** The model declined the request (stop reason refusal / content filter). */
    case REFUSAL              = 'WINTER-AI-0020';
    /** The run used more tokens than maxRunTokens. */
    case BUDGET_EXCEEDED      = 'WINTER-AI-0030';
    /** The model still asked for tools after maxIterations model calls. */
    case MAX_ITERATIONS       = 'WINTER-AI-0040';
    /** The run was cancelled (client gone, token cancelled). */
    case CANCELLED            = 'WINTER-AI-0050';
    /** A tool of the run cannot be bound (unknown, ambiguous or colliding name). */
    case TOOL_BINDING         = 'WINTER-AI-0070';
    /** The AI API was called with an invalid argument or in a wrong order. */
    case INVALID_USE          = 'WINTER-AI-0098';
    /** A winter.ai.* key is unknown, deferred or has a wrong value. */
    case CONFIG_INVALID       = 'WINTER-AI-0099';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified AI error',
            self::RATE_LIMITED, self::OVERLOADED, self::PROVIDER_UNAVAILABLE => 'The AI service is busy, try again later',
            self::PROVIDER_ERROR => 'The AI provider failed',
            self::STREAM_INTERRUPTED => 'The AI response stream was interrupted',
            self::INVALID_REQUEST => 'The AI provider rejected the request',
            self::CONTEXT_LENGTH => 'The AI request is longer than the model accepts',
            self::AUTH => 'The AI provider refused the credentials',
            self::QUOTA => 'The AI provider quota is exhausted',
            self::REFUSAL => 'The AI model declined the request',
            self::BUDGET_EXCEEDED => 'The AI token budget of this request is exhausted',
            self::MAX_ITERATIONS => 'The AI run needed more steps than allowed',
            self::CANCELLED => 'The AI run was cancelled',
            self::TOOL_BINDING => 'AI tool "{tool}" cannot be used',
            self::INVALID_USE => 'Invalid use of the AI API',
            self::CONFIG_INVALID => 'Invalid AI configuration',
        };
    }

    public function isClientVisible(): bool {
        return match ($this) {
            self::RATE_LIMITED, self::OVERLOADED, self::PROVIDER_UNAVAILABLE,
            self::REFUSAL, self::BUDGET_EXCEEDED => true,
            default => false,
        };
    }
}
