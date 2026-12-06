<?php

declare(strict_types=1);

namespace dev\winterframework\web\problem;

use dev\winterframework\web\http\HttpStatus;
use InvalidArgumentException;
use JsonSerializable;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\WebError;

/**
 * RFC 9457 problem details object (`application/problem+json`).
 *
 * A mutable builder created per error: never share one between requests.
 * Every way in (constructor and withers) applies the same rules, so an
 * instance can never hold an invalid type URI or extension member.
 */
class ProblemDetail implements JsonSerializable {
    public const ABOUT_BLANK = 'about:blank';
    /** Member names an extension may not use. */
    public const RESERVED = ['type', 'title', 'status', 'detail', 'instance'];

    private const NAME_REGEX = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/D';
    private const TYPE_REGEX = '/^[A-Za-z][A-Za-z0-9+.\-]*:[^\x00-\x20\x7F"<>\\\\^`{|}]*$/D';
    private const MAX_TYPE_LENGTH = 2048;

    /**
     * @param int $status HTTP status, 100-599
     * @param string $type absolute URI or about:blank
     * @param string|null $title null = reason phrase of $status when type is about:blank
     * @param array<string, mixed> $properties extension members
     * @throws InvalidArgumentException on an invalid status, type or extension member
     */
    public function __construct(
        private int $status,
        private string $type = self::ABOUT_BLANK,
        private ?string $title = null,
        private ?string $detail = null,
        private ?string $instance = null,
        private array $properties = []
    ) {
        self::assertStatus($status);
        self::assertType($type);
        $props = $properties;
        $this->properties = [];
        foreach ($props as $name => $value) {
            $this->withProperty((string)$name, $value);
        }
    }

    public static function forStatus(HttpStatus|int $status): static {
        return new static($status instanceof HttpStatus ? $status->getValue() : $status);
    }

    public static function forStatusAndDetail(HttpStatus|int $status, string $detail): static {
        return new static($status instanceof HttpStatus ? $status->getValue() : $status, detail: $detail);
    }

    /** @throws InvalidArgumentException unless $type is an absolute URI (scheme ":" ...) or about:blank */
    public function withType(string $type): static {
        self::assertType($type);
        $this->type = $type;
        return $this;
    }

    public function withTitle(?string $title): static {
        $this->title = $title;
        return $this;
    }

    public function withDetail(?string $detail): static {
        $this->detail = $detail;
        return $this;
    }

    public function withInstance(?string $instance): static {
        $this->instance = $instance;
        return $this;
    }

    /**
     * @throws InvalidArgumentException for reserved names, names outside
     *         [A-Za-z][A-Za-z0-9_]{0,63}, or values json_encode() cannot encode
     */
    public function withProperty(string $name, mixed $value): static {
        if (!preg_match(self::NAME_REGEX, $name)) {
            throw new WinterInvalidArgumentException('Invalid problem extension member name')
                ->withWinterErrorCode(WebError::INVALID_PROBLEM_DETAIL);
        }
        if (in_array($name, self::RESERVED, true)) {
            throw new WinterInvalidArgumentException('Problem extension member "' . $name . '" is reserved')
                ->withWinterErrorCode(WebError::INVALID_PROBLEM_DETAIL);
        }
        try {
            json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new WinterInvalidArgumentException(
                'Problem extension member "' . $name . '" is not JSON-encodable', 0, $e
            )
                ->withWinterErrorCode(WebError::INVALID_PROBLEM_DETAIL);
        }
        $this->properties[$name] = $value;
        return $this;
    }

    public function getStatus(): int {
        return $this->status;
    }

    public function getType(): string {
        return $this->type;
    }

    /** The title as set; jsonSerialize() fills in the reason phrase for about:blank. */
    public function getTitle(): ?string {
        return $this->title;
    }

    public function getDetail(): ?string {
        return $this->detail;
    }

    public function getInstance(): ?string {
        return $this->instance;
    }

    /** @return array<string, mixed> */
    public function getProperties(): array {
        return $this->properties;
    }

    /** Standard members first (omitting nulls), then extensions. */
    public function jsonSerialize(): array {
        $out = ['type' => $this->type];
        $title = $this->title;
        if ($title === null && $this->type === self::ABOUT_BLANK) {
            $title = self::reasonPhrase($this->status);
        }
        if ($title !== null) {
            $out['title'] = $title;
        }
        $out['status'] = $this->status;
        if ($this->detail !== null) {
            $out['detail'] = $this->detail;
        }
        if ($this->instance !== null) {
            $out['instance'] = $this->instance;
        }
        return $out + $this->properties;
    }

    /** Reason phrase of a status code, or null for a code HttpStatus does not know. */
    public static function reasonPhrase(int $status): ?string {
        if (!isset(HttpStatus::$OK)) {
            HttpStatus::init();
        }
        try {
            return HttpStatus::getStatus($status)->getReasonPhrase();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function assertStatus(int $status): void {
        if ($status < 100 || $status > 599) {
            throw new WinterInvalidArgumentException('Problem status must be between 100 and 599')
                ->withWinterErrorCode(WebError::INVALID_PROBLEM_DETAIL);
        }
    }

    private static function assertType(string $type): void {
        if ($type === self::ABOUT_BLANK) {
            return;
        }
        if (strlen($type) > self::MAX_TYPE_LENGTH || !preg_match(self::TYPE_REGEX, $type)) {
            throw new WinterInvalidArgumentException('Problem type must be an absolute URI or about:blank')
                ->withWinterErrorCode(WebError::INVALID_PROBLEM_DETAIL);
        }
    }
}
