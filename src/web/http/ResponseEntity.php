<?php

/** @noinspection PhpUnused */

declare(strict_types=1);

namespace dev\winterframework\web\http;

use dev\winterframework\io\stream\HttpOutputStream;
use dev\winterframework\io\stream\PrintHttpOutputStream;
use dev\winterframework\web\MediaType;
use dev\winterframework\web\problem\ProblemDetail;

class ResponseEntity {

    protected HttpHeaders $headers;
    protected mixed $body = null;
    protected HttpStatus $status;
    protected bool $statusSet;
    protected HttpOutputStream $outputStream;
    /**
     * @var HttpCookie[]
     */
    private array $cookies = [];

    public function __construct() {
        $this->headers = new HttpHeaders();
        $this->status = HttpStatus::$OK;
        $this->outputStream = new PrintHttpOutputStream();
    }

    public function merge(ResponseEntity $other): void {
        if ($this === $other) {
            return;
        }
        if (!empty($other->cookies)) {
            $this->cookies = array_merge($this->cookies, $other->cookies);
        }

        if (!empty($other->status)) {
            $this->status = $other->status;
        }

        if (
            isset($other->body) && !empty($other->body)
            && (!isset($this->body) || empty($this->body))
        ) {
            $this->body = $other->body;
        }

        $this->headers->merge($other->headers);
    }

    public function getHeaders(): HttpHeaders {
        return $this->headers;
    }

    public function setHeaders(HttpHeaders $headers): self {
        $this->headers = $headers;
        return $this;
    }

    public function setBody(mixed $body): self {
        $this->body = $body;
        return $this;
    }

    public function getBody(): mixed {
        return $this->body;
    }

    public function withHeader(string $headerName, string $headerValue): self {
        $this->headers->set($headerName, $headerValue);
        return $this;
    }

    public function getStatus(): HttpStatus {
        return $this->status;
    }

    public function withStatus(HttpStatus $status): self {
        $this->statusSet = true;
        $this->status = $status;
        return $this;
    }

    public function isStatusSet(): bool {
        return $this->statusSet;
    }

    public function withStatusCode(int $code): self {
        return self::withStatus(HttpStatus::getStatus($code));
    }

    public function withContentType(string $headerValue): self {
        $this->headers->setContentType($headerValue);
        return $this;
    }

    public function withContentLength(int $headerValue): self {
        $this->headers->setContentLength($headerValue);
        return $this;
    }

    public function withJson(mixed $body): self {
        $this->headers->setContentType(MediaType::APPLICATION_JSON);
        $this->setBody($body);
        return $this;
    }

    public function withXml(mixed $body): self {
        $this->headers->setContentType(MediaType::APPLICATION_XML);
        $this->setBody($body);
        return $this;
    }

    public function getOutputStream(): HttpOutputStream {
        return $this->outputStream;
    }

    public function setOutputStream(HttpOutputStream $outputStream): void {
        $this->outputStream = $outputStream;
    }

    /**
     * @return HttpCookie[]
     */
    public function getCookies(): array {
        return $this->cookies;
    }

    /**
     * @param HttpCookie[] $cookies
     * @return self
     */
    public function setCookies(array $cookies): self {
        $this->cookies = $cookies;
        return $this;
    }

    public function withCookie(
        string $name,
        string $value = '',
        int $expires = 0,
        string $path = '',
        string $domain = '',
        bool $secure = false,
        bool $httponly = false,
        string $samesite = ''
    ): self {

        $this->cookies[] = new HttpCookie($name, $value, $expires, $path, $domain, $secure, $httponly, $samesite);

        return $this;
    }

    /**
     * #################################
     *  Static Methods
     *
     * @param mixed|null $body
     * @return static
     */
    public static function ok(mixed $body = null): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$OK);
        if ($body) {
            $obj->setBody($body);
        }
        return $obj;
    }

    public static function badRequest(): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$BAD_REQUEST);
        return $obj;
    }

    public static function accepted(): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$ACCEPTED);
        return $obj;
    }

    public static function created(string $location): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$CREATED);
        $obj->headers->setLocation($location);
        return $obj;
    }

    public static function noContent(): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$NO_CONTENT);
        return $obj;
    }

    public static function notFound(): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$NOT_FOUND);
        return $obj;
    }

    public static function unprocessableEntity(): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$UNPROCESSABLE_ENTITY);
        return $obj;
    }

    public static function unauthorized(): self {
        $obj = new self();
        $obj->withStatus(HttpStatus::$UNAUTHORIZED);
        return $obj;
    }

    /**
     * An RFC 9457 problem response (2.4+): the problem's status,
     * Content-Type application/problem+json and the problem as body. For
     * interceptors and controllers answering in the problem-details format.
     */
    public static function problem(ProblemDetail $problem): self {
        if (!isset(HttpStatus::$OK)) {
            HttpStatus::init();
        }
        $obj = new self();
        $obj->withStatus(\dev\winterframework\web\problem\ErrorResponseException::httpStatus($problem->getStatus()));
        $obj->withContentType(MediaType::APPLICATION_PROBLEM_JSON);
        $obj->setBody($problem);
        return $obj;
    }

    public static function getUnauthorizedBody(string $err = 'Unauthorized'): array {
        $body = [
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'status' => HttpStatus::$UNAUTHORIZED->getValue(),
            'message' => HttpStatus::$UNAUTHORIZED->getReasonPhrase(),
            'error' => $err
        ];
        // 2.4+: the framework's default veto body carries its code (doc 15 §6.3).
        if (\dev\winterframework\exception\code\ErrorCodeSettings::includeCode()) {
            $body['code'] = \dev\winterframework\exception\code\WebError::UNAUTHORIZED_DEFAULT->value;
        }
        return $body;
    }

    public static function defaultBody(array $data = []): array {
        return array_merge([
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'status' => HttpStatus::$OK->getValue(),
            'message' => 'Success',
            'error' => null
        ], $data);
    }

    public static function movedAway(bool $isTemporary = true): self {
        $obj = new self();
        $obj->withStatus($isTemporary ? HttpStatus::$MOVED_TEMPORARILY : HttpStatus::$MOVED_PERMANENTLY);
        return $obj;
    }

    public static function status(HttpStatus $status): self {
        $obj = new self();
        $obj->withStatus($status);
        return $obj;
    }
}
