<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\resilience\stereotype\Retryable;

/**
 * Immutable boot-time metadata of one #[HttpExchange] interface method,
 * built by {@see ExchangeMethodFactory}. Holds no per-call state.
 */
final class ExchangeMethod {
    public const BIND_PATH = 'path';
    public const BIND_QUERY = 'query';
    public const BIND_HEADER = 'header';
    public const BIND_HEADERS = 'headers';
    public const BIND_COOKIE = 'cookie';
    public const BIND_BODY = 'body';
    public const BIND_FORM = 'form';
    public const BIND_CANCEL = 'cancel';
    public const BIND_CALLBACK = 'callback';
    public const BIND_DECODER = 'decoder';

    /**
     * @param string $template path template relative to the client's base URL, e.g. "/repos/{owner}"
     * @param array<string, string> $headers static class + method headers, placeholders resolved
     * @param string[] $accept
     * @param list<array{kind: string, name: string, index: int, required: bool, hasDefault: bool, default: mixed}> $bindings
     * @param array{kind: string, nullable: bool, class?: string, scalar?: string, of?: array, body?: array} $returns
     */
    public function __construct(
        public readonly string $interface,
        public readonly string $name,
        public readonly string $httpMethod,
        public readonly string $template,
        public readonly array $headers,
        public readonly array $accept,
        public readonly ?string $contentType,
        public readonly array $bindings,
        public readonly array $returns,
        public readonly bool $nullOn404,
        public readonly bool $idempotent,
        public readonly ?Retryable $retryable,
        public readonly string $decoder,
    ) {
    }

    /** "Interface::method", the retry and log name. */
    public function key(): string {
        return $this->interface . '::' . $this->name;
    }

    public function shortKey(): string {
        $pos = strrpos($this->interface, '\\');
        return ($pos === false ? $this->interface : substr($this->interface, $pos + 1)) . '::' . $this->name;
    }

    public function isStream(): bool {
        return $this->returns['kind'] === 'stream';
    }

    public function returnsEntity(): bool {
        return $this->returns['kind'] === 'entity';
    }
}
