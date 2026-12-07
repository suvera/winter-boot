<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\exception\WinterException;

/**
 * The parts of a client group a {@see HttpClientGroupConfigurer} may set.
 * Valid only during configure(); frozen right after, still in the master.
 */
final class HttpClientGroupSpec {
    /** @var HttpClientInterceptor[] */
    private array $interceptors = [];
    private ?HttpExchangeErrorMapper $errorMapper = null;
    private ?string $baseUrl = null;
    private bool $frozen = false;

    public function __construct(public readonly string $group) {
    }

    public function addInterceptor(HttpClientInterceptor $interceptor): void {
        $this->assertOpen();
        $this->interceptors[] = $interceptor;
    }

    public function setErrorMapper(?HttpExchangeErrorMapper $mapper): void {
        $this->assertOpen();
        $this->errorMapper = $mapper;
    }

    /** Validated like config (http/https, host, no userinfo) and checked against credential hosts. */
    public function setBaseUrl(string $baseUrl): void {
        $this->assertOpen();
        ExchangeMethodFactory::assertBaseUrl($baseUrl, 'baseUrl of client group "' . $this->group . '" (configurer)');
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /** @return HttpClientInterceptor[] */
    public function getInterceptors(): array {
        return $this->interceptors;
    }

    public function getErrorMapper(): ?HttpExchangeErrorMapper {
        return $this->errorMapper;
    }

    public function getBaseUrl(): ?string {
        return $this->baseUrl;
    }

    public function freeze(): void {
        $this->frozen = true;
    }

    private function assertOpen(): void {
        if ($this->frozen) {
            throw new WinterException('Client group "' . $this->group . '" is frozen; configure it only in'
                . ' HttpClientGroupConfigurer::configure()')->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
    }
}
