<?php
declare(strict_types=1);

namespace dev\winterframework\test\web\client;

use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\web\client\exchange\ExchangeMethodFactory;
use dev\winterframework\web\client\exchange\HttpClientGroupConfigurer;
use dev\winterframework\web\client\exchange\HttpClientGroupRegistry;
use dev\winterframework\web\client\exchange\HttpExchangeInvoker;
use dev\winterframework\web\client\exchange\ProxyFileStore;
use dev\winterframework\web\client\exchange\ProxyGenerator;
use dev\winterframework\web\client\RestClientTransport;

/**
 * Builds an #[HttpExchange] client without booting an application (2.4+):
 * the proxy is generated into a private temp directory and the client calls
 * through $transport (usually a {@see RecordingTransport}).
 */
final class HttpExchangeTestFactory {

    private function __construct() {
    }

    /**
     * @template T of object
     * @param class-string<T> $interface
     * @param array<string, mixed> $group group settings as under winter.http.clients.groups.<name>
     *        (headers.X, auth.*, propagate.*, throwOnError, ...); restTemplate/transport bean names are not available
     * @param array<string, string> $properties values for ${key} placeholders
     * @param HttpClientGroupConfigurer[] $configurers
     * @return T
     */
    public static function create(
        string $interface,
        RestClientTransport $transport,
        string $baseUrl = '',
        array $group = [],
        array $properties = [],
        array $configurers = [],
        ?RetryPolicyRegistry $retry = null,
        ?\Closure $currentRequest = null
    ): object {
        $definition = ExchangeMethodFactory::forInterface($interface, static fn(string $k) => $properties[$k] ?? null);
        if ($baseUrl !== '') {
            $group['baseUrl'] = $baseUrl;
        }
        // The test transport is the caller's own: it may carry credentials.
        $group['transportTrusted'] ??= true;
        $built = HttpClientGroupRegistry::buildGroup($definition->group, $group, null, null, $configurers, null,
            $currentRequest ?? static fn() => null, $transport);
        $retry ??= RetryPolicyRegistry::of(null);
        HttpClientGroupRegistry::validateClient($definition, $built, $retry);
        $proxy = ProxyGenerator::generate($interface);
        $dir = rtrim(sys_get_temp_dir(), '/') . '/winter-boot-' . posix_geteuid() . '/http-proxies/test';
        (new ProxyFileStore($dir))->load($proxy);
        $class = $proxy->className;
        return new $class(new HttpExchangeInvoker($definition, $built, static fn() => $retry));
    }
}
