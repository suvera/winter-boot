<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\web\client\RestTemplate;

/**
 * One frozen client group (2.4+): its own RestTemplate, base URL, ordered
 * interceptor chain and error mapper. Built and validated in the master by
 * {@see HttpClientGroupRegistry::buildAll()} before the fork; workers inherit
 * it copy-on-write and never call a setter on it or its template.
 */
final class HttpClientGroup {
    /**
     * @param HttpClientInterceptor[] $interceptors outermost first
     * @param string[] $trustedHosts exact hosts or "*.suffix" patterns
     */
    public function __construct(
        public readonly string $name,
        public readonly RestTemplate $template,
        public readonly string $baseUrl,
        public readonly array $interceptors,
        public readonly ?HttpExchangeErrorMapper $errorMapper,
        public readonly bool $throwOnError,
        public readonly bool $staticAuth,
        public readonly bool $cookies,
        public readonly array $trustedHosts,
    ) {
    }

    /** Host of the group's base URL, lower case ('' when none is set). */
    public function baseHost(): string {
        return $this->baseUrl === '' ? '' : strtolower((string)parse_url($this->baseUrl, PHP_URL_HOST));
    }

    /** Whether $host matches propagate.trustedHosts (exact, or "*.example.com" for subdomains). */
    public static function hostMatches(string $host, array $patterns): bool {
        $host = strtolower(trim($host, '[]'));
        foreach ($patterns as $pattern) {
            $pattern = strtolower(trim((string)$pattern, '[]'));
            if ($pattern === '') {
                continue;
            }
            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 1);
                if (strlen($host) > strlen($suffix) && str_ends_with($host, $suffix)) {
                    return true;
                }
            } elseif ($host === $pattern) {
                return true;
            }
        }
        return false;
    }
}
