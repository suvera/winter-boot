<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/**
 * The provider could not be reached or failed: provider_unavailable,
 * connect_failed, timeout (503, client-visible, WINTER-AI-0003),
 * provider_error (500, WINTER-AI-0004) or stream_interrupted (500,
 * WINTER-AI-0005, after output had started).
 */
class AiProviderException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::PROVIDER_UNAVAILABLE;

    public const UNAVAILABLE = 'provider_unavailable';
    public const CONNECT_FAILED = 'connect_failed';
    public const TIMEOUT = 'timeout';
    public const ERROR = 'provider_error';
    public const STREAM_INTERRUPTED = 'stream_interrupted';

    public static function of(string $aiCode, ?Throwable $previous = null): self {
        return match ($aiCode) {
            self::ERROR => new self($aiCode, 500, $previous, AiError::PROVIDER_ERROR->template())
                ->withWinterErrorCode(AiError::PROVIDER_ERROR),
            self::STREAM_INTERRUPTED => new self($aiCode, 500, $previous, AiError::STREAM_INTERRUPTED->template())
                ->withWinterErrorCode(AiError::STREAM_INTERRUPTED),
            default => new self($aiCode, 503, $previous),
        };
    }
}
