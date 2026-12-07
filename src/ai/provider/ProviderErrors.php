<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider;

use dev\winterframework\ai\exception\AiAuthenticationException;
use dev\winterframework\ai\exception\AiContextLengthException;
use dev\winterframework\ai\exception\AiException;
use dev\winterframework\ai\exception\AiOverloadedException;
use dev\winterframework\ai\exception\AiProviderException;
use dev\winterframework\ai\exception\AiQuotaException;
use dev\winterframework\ai\exception\AiRateLimitedException;
use dev\winterframework\ai\exception\AiRequestException;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\client\HttpStatusCodeException;

/**
 * Pure mapping of provider failures to AI exceptions. Only the provider's
 * error type and code (identifiers) are read and logged; its message can
 * quote request content and is never logged, kept or forwarded.
 */
final class ProviderErrors {
    use Wlf4p;

    private const IDENT = '/^[A-Za-z0-9_.-]{1,64}$/D';

    private function __construct() {
    }

    public static function fromHttp(HttpStatusCodeException $e, string $provider): AiException {
        [$type, $code, $message] = self::parse($e->getResponseBody());
        $mapped = self::map($e->getStatusCode(), $type, $code, $message, $e);
        self::logWarning('AI provider call failed', [
            'provider' => $provider,
            'status' => $e->getStatusCode(),
            'type' => $type ?? '-',
            'code' => $mapped->getAiCode(),
        ]);
        return $mapped;
    }

    /** Maps a status (0 for a mid-stream error event) and the provider's error type/code. */
    public static function map(int $status, ?string $type, ?string $code, string $message = '', ?\Throwable $previous = null): AiException {
        if ($type === 'overloaded_error' || $status === 529) {
            return new AiOverloadedException($previous);
        }
        if ($code === 'insufficient_quota' || $type === 'insufficient_quota' || $type === 'billing_error' || $status === 402) {
            return new AiQuotaException($previous);
        }
        if ($status === 429 || $type === 'rate_limit_error') {
            return new AiRateLimitedException($previous);
        }
        if (in_array($status, [401, 403], true) || $type === 'authentication_error' || $type === 'permission_error') {
            return new AiAuthenticationException($previous);
        }
        if (in_array($status, [408, 502, 503, 504], true)) {
            return AiProviderException::of(AiProviderException::UNAVAILABLE, $previous);
        }
        if ($status >= 400 && $status < 500 || $type === 'invalid_request_error' || $type === 'request_too_large'
            || $type === 'not_found_error') {
            if ($code === 'context_length_exceeded' || self::looksLikeContextLength($message)) {
                return new AiContextLengthException($previous);
            }
            return new AiRequestException($previous);
        }
        return AiProviderException::of(AiProviderException::ERROR, $previous);
    }

    /** @return array{0: ?string, 1: ?string, 2: string} error type, error code, message (never logged) */
    public static function parse(string $body): array {
        try {
            $json = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, null, ''];
        }
        return self::fromErrorObject(is_array($json) ? ($json['error'] ?? null) : null);
    }

    /** @return array{0: ?string, 1: ?string, 2: string} */
    public static function fromErrorObject(mixed $error): array {
        if (!is_array($error)) {
            return [null, null, ''];
        }
        $type = $error['type'] ?? null;
        $code = $error['code'] ?? null;
        $message = $error['message'] ?? '';
        return [
            is_string($type) && preg_match(self::IDENT, $type) ? $type : null,
            is_string($code) && preg_match(self::IDENT, $code) ? $code : null,
            is_string($message) ? mb_strcut($message, 0, 500) : '',
        ];
    }

    private static function looksLikeContextLength(string $message): bool {
        $m = strtolower($message);
        return str_contains($m, 'prompt is too long') || str_contains($m, 'context length')
            || str_contains($m, 'context window') || str_contains($m, 'maximum context');
    }
}
