<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use Closure;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\Configuration;
use dev\winterframework\stereotype\Service;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\client\DefaultRestClientTransport;
use dev\winterframework\web\client\RestClientTransport;
use dev\winterframework\web\client\ApiVersionInserter;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\web\client\exchange\interceptor\ClientMetricsInterceptor;
use dev\winterframework\web\client\exchange\interceptor\PropagateRequestHeadersInterceptor;
use dev\winterframework\web\client\exchange\interceptor\StaticAuthInterceptor;
use dev\winterframework\web\client\exchange\interceptor\TraceContextInterceptor;
use Throwable;

/**
 * The #[HttpExchange] clients of an application and their client groups
 * (2.4+). Clients are registered while the context is built; groups are
 * built, validated and frozen by {@see buildAll()} in the master after the
 * modules loaded and before the server starts, so a bad group, credential
 * host or retry policy stops startup instead of failing the first call.
 * Workers inherit the frozen groups copy-on-write.
 */
final class HttpClientGroupRegistry {
    use Wlf4p;

    public const PREFIX = 'winter.http.clients.';
    private const GROUP_KEYS = ['baseUrl', 'timeout', 'connectTimeout', 'streamIdleTimeout', 'throwOnError',
        'restTemplate', 'transport', 'transportTrusted', 'interceptors', 'auth.type', 'auth.token', 'auth.username',
        'auth.password', 'auth.name', 'auth.value', 'propagate.headers', 'propagate.cookies', 'propagate.trustedHosts',
        'apiVersion.insert', 'apiVersion.name', 'apiVersion.index', 'apiVersion.default'];

    /** @var array<string, ExchangeClientDefinition> by interface */
    private array $definitions = [];
    /** @var array<string, string> interface => generated proxy class */
    private array $proxyClasses = [];
    /** @var array<string, string> interface => proxy file name */
    private array $proxyFiles = [];
    /** @var array<string, HttpClientGroup> */
    private array $groups = [];
    private bool $built = false;

    public function __construct(private readonly PropertyContext $props) {
    }

    public function addClient(ExchangeClientDefinition $definition, string $proxyClass, string $proxyFile = ''): void {
        $this->definitions[$definition->interface] = $definition;
        $this->proxyClasses[$definition->interface] = $proxyClass;
        if ($proxyFile !== '') {
            $this->proxyFiles[$definition->interface] = $proxyFile;
        }
    }

    /** @return list<string> the generated proxy file names, for pre-generation */
    public function getProxyFiles(): array {
        return array_values($this->proxyFiles);
    }

    /**
     * 2.4+ (test boots): a test double replaced this client, so it is never
     * called and its group is neither required nor built for it.
     */
    public function removeClient(string $interface): void {
        unset($this->definitions[$interface], $this->proxyClasses[$interface], $this->proxyFiles[$interface]);
    }

    /** @return array<string, ExchangeClientDefinition> */
    public function getDefinitions(): array {
        return $this->definitions;
    }

    public function isBuilt(): bool {
        return $this->built;
    }

    /** A client proxy for $interface; its group is looked up on each call, so creation order never matters. */
    public function create(string $interface, ApplicationContext $ctx): object {
        $definition = $this->definitions[$interface] ?? null;
        if ($definition === null) {
            throw new WinterException('No #[HttpExchange] client registered for ' . $interface)
                ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        $proxy = $this->proxyClasses[$interface];
        $invoker = new HttpExchangeInvoker(
            $definition,
            fn() => $this->group($definition->group),
            static fn() => RetryPolicyRegistry::of($ctx)
        );
        return new $proxy($invoker);
    }

    public function group(string $name): HttpClientGroup {
        $group = $this->groups[$name] ?? null;
        if ($group === null) {
            throw new WinterException('HTTP client group "' . $name . '" is not built yet; clients can be called'
                . ' once the application started')->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        return $group;
    }

    /**
     * Builds, validates and freezes every group used by a client. Master only, before the fork.
     *
     * @throws WinterException
     */
    public function buildAll(ApplicationContext $ctx, ClassResources $resources): void {
        if ($this->built) {
            return;
        }
        $configured = $this->groupNames();
        $used = [];
        foreach ($this->definitions as $d) {
            $used[$d->group] = true;
        }
        foreach (array_keys($used) as $name) {
            if ($name !== 'default' && !in_array($name, $configured, true)) {
                throw new WinterException('HTTP client group "' . $name . '" is used by a client but not configured under '
                    . self::PREFIX . 'groups')->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
        }
        $configurers = $this->configurers($ctx, $resources);
        $metrics = static function () use ($ctx): ?PrometheusMetricRegistry {
            return $ctx->hasBeanByClass(PrometheusMetricRegistry::class)
                ? $ctx->beanByClass(PrometheusMetricRegistry::class) : null;
        };
        $names = array_keys($used);
        sort($names);
        $groups = [];
        foreach ($names as $name) {
            $groups[$name] = self::buildGroup($name, $this->groupConfig($name), $this->props, $ctx, $configurers,
                $metrics, static fn() => $ctx->getCurrentHttpRequest());
        }
        $retry = RetryPolicyRegistry::of($ctx);
        foreach ($this->definitions as $d) {
            self::validateClient($d, $groups[$d->group], $retry);
        }
        $this->groups = $groups;
        $this->built = true;
        foreach ($this->definitions as $d) {
            $g = $groups[$d->group];
            $host = $d->absoluteBase !== null ? (string)parse_url($d->absoluteBase, PHP_URL_HOST) : $g->baseHost();
            self::logInfo('HTTP client ' . $d->interface . ' -> group "' . $g->name . '" (' . $host . '), '
                . count($d->methods) . ' methods, proxy ' . substr($this->proxyClasses[$d->interface],
                    (int)strrpos($this->proxyClasses[$d->interface], '\\') + 1));
        }
    }

    /**
     * Builds one group from its config and the configurers. Static so the test kit
     * can build a group without an application context.
     *
     * @param array<string, mixed> $config keys relative to the group
     * @param HttpClientGroupConfigurer[] $configurers
     * @param Closure(): ?PrometheusMetricRegistry|null $metrics
     * @param Closure(): ?\dev\winterframework\web\http\HttpRequest $currentRequest
     * @throws WinterException
     */
    public static function buildGroup(
        string $name,
        array $config,
        ?PropertyContext $props,
        ?ApplicationContext $ctx,
        array $configurers,
        ?Closure $metrics,
        Closure $currentRequest,
        ?RestClientTransport $transportOverride = null
    ): HttpClientGroup {
        $where = 'client group "' . $name . '"';
        foreach (array_keys($config) as $key) {
            if (!in_array($key, self::GROUP_KEYS, true) && !str_starts_with((string)$key, 'headers.')) {
                throw new WinterException('Unknown key ' . self::PREFIX . 'groups.' . $name . '.' . $key)
                    ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
        }
        $authType = strtolower(trim((string)($config['auth.type'] ?? 'none')));
        if ($authType === 'relay') {
            throw new WinterException('auth.type: relay on ' . $where . ' needs the security module\'s TokenRelay,'
                . ' which this release does not ship yet; the call is never sent without it')
                ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        if (!in_array($authType, ['', 'none', 'bearer', 'basic', 'header'], true)) {
            throw new WinterException('auth.type on ' . $where . ' must be none, bearer, basic, header or relay')
                ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }

        // The group's own template: a clone of a named bean, or a new one. Never a shared bean itself.
        $templateBean = trim((string)($config['restTemplate'] ?? ''));
        $transportBean = trim((string)($config['transport'] ?? ''));
        if ($templateBean !== '' && $transportBean !== '') {
            throw new WinterException($where . ' sets both restTemplate and transport; set the transport on the'
                . ' RestTemplate bean instead')->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        if ($templateBean !== '') {
            $bean = self::bean($ctx, $templateBean, $where);
            if (!$bean instanceof RestTemplate) {
                throw new WinterException('restTemplate of ' . $where . ' is not a RestTemplate bean')
                    ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
            $template = clone $bean;
        } else {
            $transport = $transportOverride;
            if ($transportBean !== '') {
                $transport = self::bean($ctx, $transportBean, $where);
                if (!$transport instanceof RestClientTransport) {
                    throw new WinterException('transport of ' . $where . ' is not a RestClientTransport bean')
                        ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
                }
            }
            $template = new RestTemplate($transport);
            $template->setTimeout((float)($props?->get('winter.rest.timeout', RestTemplate::DEFAULT_TIMEOUT)
                ?? RestTemplate::DEFAULT_TIMEOUT));
            $template->setConnectTimeout((float)($props?->get('winter.rest.connect-timeout',
                RestTemplate::DEFAULT_CONNECT_TIMEOUT) ?? RestTemplate::DEFAULT_CONNECT_TIMEOUT));
            $template->setStreamIdleTimeout((float)($props?->get('winter.rest.stream-idle-timeout',
                RestTemplate::DEFAULT_STREAM_IDLE_TIMEOUT) ?? RestTemplate::DEFAULT_STREAM_IDLE_TIMEOUT));
        }
        foreach (['timeout' => 'setTimeout', 'connectTimeout' => 'setConnectTimeout',
                     'streamIdleTimeout' => 'setStreamIdleTimeout'] as $key => $setter) {
            if (isset($config[$key])) {
                if (!is_numeric($config[$key]) || (float)$config[$key] <= 0) {
                    throw new WinterException($key . ' of ' . $where . ' must be a positive number of seconds')
                        ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
                }
                $template->$setter((float)$config[$key]);
            }
        }
        // 2.4+ (doc 10): the group's API version inserter, on its own template only.
        $apiVersion = [];
        foreach ($config as $key => $value) {
            if (str_starts_with((string)$key, 'apiVersion.')) {
                $apiVersion[substr((string)$key, 11)] = $value;
            }
        }
        if ($apiVersion !== []) {
            ApiVersionInserter::configure($template, $apiVersion, self::PREFIX . 'groups.' . $name . '.apiVersion');
        }
        $template->setThrowOnError(true);
        $template->setErrorHandler(null);
        foreach ($config as $key => $value) {
            if (str_starts_with((string)$key, 'headers.')) {
                $header = substr((string)$key, 8);
                if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $header) || is_array($value)
                    || strpbrk((string)$value, "\r\n\0") !== false) {
                    throw new WinterException('Invalid header in ' . $where . ' (headers.' . substr($header, 0, 64) . ')')
                        ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
                }
                $template->setDefaultHeader($header, (string)$value);
            }
        }

        $baseUrl = rtrim(trim((string)($config['baseUrl'] ?? '')), '/');
        if ($baseUrl !== '') {
            ExchangeMethodFactory::assertBaseUrl($baseUrl, 'baseUrl of ' . $where);
        }
        $trusted = self::stringList($config['propagate.trustedHosts'] ?? [], 'propagate.trustedHosts', $where);
        $propagate = self::stringList($config['propagate.headers'] ?? [], 'propagate.headers', $where);
        foreach ($propagate as $h) {
            if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $h)) {
                throw new WinterException('Invalid header name in propagate.headers of ' . $where)
                    ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
            if (in_array(strtolower($h), ['authorization', 'cookie', 'proxy-authorization', 'host'], true)) {
                throw new WinterException('propagate.headers of ' . $where . ' cannot copy ' . $h
                    . '; use auth.type: relay or propagate.cookies')->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
        }
        $cookies = self::bool($config['propagate.cookies'] ?? false);

        $spec = new HttpClientGroupSpec($name);
        foreach (self::stringList($config['interceptors'] ?? [], 'interceptors', $where) as $beanName) {
            $i = self::bean($ctx, $beanName, $where);
            if (!$i instanceof HttpClientInterceptor) {
                throw new WinterException('interceptors of ' . $where . ' names a bean that is not an HttpClientInterceptor')
                    ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
            $spec->addInterceptor($i);
        }
        foreach ($configurers as $configurer) {
            $configurer->configure($name, $template, $spec);
        }
        $spec->freeze();
        if ($spec->getBaseUrl() !== null) {
            $baseUrl = $spec->getBaseUrl();
        }
        $baseHost = $baseUrl === '' ? '' : strtolower((string)parse_url($baseUrl, PHP_URL_HOST));

        $interceptors = $spec->getInterceptors();
        if ($propagate !== [] || $cookies) {
            $interceptors[] = new PropagateRequestHeadersInterceptor($currentRequest, $propagate, $cookies, $trusted);
        }
        $staticAuth = !in_array($authType, ['', 'none'], true);
        if ($staticAuth) {
            $interceptors[] = self::authInterceptor($authType, $config, $baseHost, $trusted, $where);
        }
        $interceptors[] = new TraceContextInterceptor();
        $interceptors[] = new ClientMetricsInterceptor($name, $metrics);

        if (($staticAuth || $cookies) && !$template->getTransport() instanceof DefaultRestClientTransport
            && !self::bool($config['transportTrusted'] ?? false)) {
            throw new WinterException($where . ' sends credentials over a custom transport; set transportTrusted: true'
                . ' once the transport never re-sends headers to a redirect target')
                ->withWinterErrorCode(HttpClError::CREDENTIAL_HOST_REFUSED);
        }

        return new HttpClientGroup($name, $template, $baseUrl, $interceptors, $spec->getErrorMapper(),
            self::bool($config['throwOnError'] ?? true), $staticAuth, $cookies, $trusted);
    }

    /** Checks one client against its group: base URL, credential hosts, throwOnError, retry policies. */
    public static function validateClient(ExchangeClientDefinition $d, HttpClientGroup $g, ?RetryPolicyRegistry $retry): void {
        $base = $d->absoluteBase ?? $g->baseUrl;
        if ($base === '') {
            throw new WinterException('HTTP client ' . $d->interface . ' has no base URL: set an absolute #[HttpExchange]'
                . ' url or ' . self::PREFIX . 'groups.' . $g->name . '.baseUrl')
                ->withWinterErrorCode(HttpClError::URL_INVALID);
        }
        $host = strtolower((string)parse_url($base, PHP_URL_HOST));
        if ($g->staticAuth && $host !== $g->baseHost() && !HttpClientGroup::hostMatches($host, $g->trustedHosts)) {
            throw new WinterException('HTTP client ' . $d->interface . ' of group "' . $g->name . '" targets host ' . $host
                . ', which is neither the group base host nor in propagate.trustedHosts; the group auth is not sent there')
                ->withWinterErrorCode(HttpClError::CREDENTIAL_HOST_REFUSED);
        }
        if ($g->cookies && !HttpClientGroup::hostMatches($host, $g->trustedHosts)) {
            throw new WinterException('HTTP client ' . $d->interface . ' of group "' . $g->name . '" forwards cookies to host '
                . $host . ', which is not in propagate.trustedHosts')->withWinterErrorCode(HttpClError::CREDENTIAL_HOST_REFUSED);
        }
        foreach ($d->methods as $m) {
            if (!$g->throwOnError && !$m->returnsEntity()) {
                throw new WinterException('Group "' . $g->name . '" has throwOnError: false, so ' . $m->shortKey()
                    . ' must return ResponseEntity')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
            }
            if ($m->retryable !== null && $retry !== null) {
                $retry->resolve($m->retryable, $m->key());
            }
        }
    }

    /** @return string[] group names configured under winter.http.clients.groups */
    private function groupNames(): array {
        $prefix = self::PREFIX . 'groups.';
        $names = [];
        foreach (array_keys($this->props->getAll()) as $key) {
            if (str_starts_with((string)$key, $prefix)) {
                $name = explode('.', substr((string)$key, strlen($prefix)), 2)[0];
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }
        return array_keys($names);
    }

    /** @return array<string, mixed> */
    private function groupConfig(string $name): array {
        $prefix = self::PREFIX . 'groups.' . $name . '.';
        $out = [];
        foreach ($this->props->getAll() as $key => $value) {
            if (str_starts_with((string)$key, $prefix)) {
                $out[substr((string)$key, strlen($prefix))] = $this->props->get((string)$key);
            }
        }
        return $out;
    }

    /** @return HttpClientGroupConfigurer[] beans implementing it, ordered by class name */
    private function configurers(ApplicationContext $ctx, ClassResources $resources): array {
        $classes = [];
        foreach ($resources as $class) {
            /** @var ClassResource $class */
            $cls = $class->getClass()->getName();
            $isBean = $class->getAttribute(Component::class) !== null
                || $class->getAttribute(Service::class) !== null
                || $class->getAttribute(Configuration::class) !== null;
            if ($isBean && is_a($cls, HttpClientGroupConfigurer::class, true)) {
                $classes[] = $cls;
            }
        }
        sort($classes);
        $out = [];
        foreach ($classes as $cls) {
            $bean = $ctx->beanByClass($cls);
            if ($bean instanceof HttpClientGroupConfigurer) {
                $out[] = $bean;
            }
        }
        return $out;
    }

    private static function authInterceptor(string $type, array $config, string $baseHost, array $trusted, string $where): HttpClientInterceptor {
        $value = fn(string $k) => is_scalar($config[$k] ?? null) ? (string)$config[$k] : '';
        $check = static function (string $v) use ($where): void {
            if (strpbrk($v, "\r\n\0") !== false) {
                throw new WinterException('auth value of ' . $where . ' contains CR/LF')
                    ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
        };
        switch ($type) {
            case 'bearer':
                if ($value('auth.token') === '') {
                    throw new WinterException('auth.type: bearer on ' . $where . ' needs auth.token')
                        ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
                }
                $check($value('auth.token'));
                return StaticAuthInterceptor::bearer($value('auth.token'), $baseHost, $trusted);
            case 'basic':
                if ($value('auth.username') === '' || str_contains($value('auth.username'), ':')) {
                    throw new WinterException('auth.type: basic on ' . $where . ' needs auth.username (without ":")'
                        . ' and auth.password')->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
                }
                return StaticAuthInterceptor::basic($value('auth.username'), $value('auth.password'), $baseHost, $trusted);
            default:
                $name = $value('auth.name');
                if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) || $value('auth.value') === '') {
                    throw new WinterException('auth.type: header on ' . $where . ' needs a valid auth.name and auth.value')
                        ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
                }
                $check($value('auth.value'));
                return new StaticAuthInterceptor($name, $value('auth.value'), $baseHost, $trusted);
        }
    }

    private static function bean(?ApplicationContext $ctx, string $name, string $where): object {
        try {
            $bean = $ctx !== null && $ctx->hasBeanByName($name) ? $ctx->beanByName($name) : null;
        } catch (Throwable $e) {
            throw new WinterException('Bean "' . $name . '" named by ' . $where . ' could not be created ('
                . $e::class . ')', 0, $e)->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        if (!is_object($bean)) {
            throw new WinterException('Bean "' . $name . '" named by ' . $where . ' does not exist')
                ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        return $bean;
    }

    /** @return string[] */
    private static function stringList(mixed $value, string $key, string $where): array {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (!is_array($value)) {
            throw new WinterException($key . ' of ' . $where . ' must be a list')
                ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        $out = [];
        foreach ($value as $v) {
            if (!is_scalar($v) || trim((string)$v) === '') {
                throw new WinterException($key . ' of ' . $where . ' must list non-empty strings')
                    ->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
            }
            $out[] = trim((string)$v);
        }
        return $out;
    }

    private static function bool(mixed $v): bool {
        if (is_string($v)) {
            return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
        }
        return (bool)$v;
    }
}
