<?php

declare(strict_types=1);

namespace dev\winterframework\core\context;

use dev\winterframework\cache\CacheManager;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\core\web\error\ErrorBodyConfig;
use dev\winterframework\event\ApplicationEventPublisher;
use dev\winterframework\event\DefaultApplicationEventPublisher;
use dev\winterframework\event\EventListenerRegistry;
use dev\winterframework\event\EventsConfig;
use dev\winterframework\event\outbox\OutboxStore;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\stereotype\event\EventListener;
use dev\winterframework\cache\CacheResolver;
use dev\winterframework\cache\impl\DefaultCacheManager;
use dev\winterframework\cache\impl\SimpleCacheResolver;
use dev\winterframework\cache\impl\SimpleKeyGenerator;
use dev\winterframework\cache\KeyGenerator;
use dev\winterframework\core\aop\AopInterceptorRegistry;
use dev\winterframework\core\web\config\DefaultWebMvcConfigurer;
use dev\winterframework\core\web\config\WebMvcConfigurer;
use dev\winterframework\core\web\error\DefaultErrorController;
use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\core\web\ResponseRenderer;
use dev\winterframework\exception\IllegalStateException;
use dev\winterframework\exception\ModuleException;
use dev\winterframework\exception\NoUniqueBeanDefinitionException;
use dev\winterframework\io\metrics\prometheus\DefaultPrometheusMetricProvider;
use dev\winterframework\io\metrics\prometheus\KvAdapter;
use dev\winterframework\io\metrics\prometheus\NoAdapter;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\io\timer\IdleCheckRegistry;
use dev\winterframework\pdbc\DataSource;
use dev\winterframework\pdbc\datasource\DataSourceBuilder;
use dev\winterframework\pdbc\multitenant\MultiTenantManager;
use dev\winterframework\pdbc\multitenant\TenantDataSourceProvider;
use dev\winterframework\pdbc\PdbcTemplate;
use dev\winterframework\pdbc\pdo\PdoTemplateProvider;
use dev\winterframework\ppa\EntityRegistry;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\stereotype\openapi\Schema;
use dev\winterframework\stereotype\StereoTyped;
use dev\winterframework\stereotype\Module;
use dev\winterframework\stereotype\ppa\Table;
use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\txn\PlatformTransactionManager;
use dev\winterframework\util\concurrent\DefaultLockManager;
use dev\winterframework\util\concurrent\LockManager;
use dev\winterframework\validation\DefaultValidator;
use dev\winterframework\validation\Validator;
use dev\winterframework\web\client\ApiVersionInserter;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\exception\WinterException;
use dev\winterframework\exception\code\TestError;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\stereotype\test\TestBean;
use dev\winterframework\exception\ClassNotFoundException;
use dev\winterframework\type\TypeAssert;
use dev\winterframework\core\app\WinterCliArguments;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\exception\code\ErrorCodeCatalog;
use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\stereotype\web\client\HttpExchange;
use dev\winterframework\web\client\exchange\ExchangeMethodFactory;
use dev\winterframework\web\client\exchange\HttpClientGroupRegistry;
use dev\winterframework\web\client\exchange\HttpExchangeClientFactory;
use dev\winterframework\web\client\exchange\ProxyFileStore;
use dev\winterframework\web\client\exchange\ProxyGenerator;
use dev\winterframework\exception\code\PdbcError;
use dev\winterframework\exception\code\CoreError;

abstract class WinterApplicationContextBuilder implements ApplicationContext {
    use Wlf4p;
    /**
     * @var WinterBeanProviderContext
     */
    protected BeanProviderContext $beanProvider;
    protected ClassResources $resources;
    protected PropertyContext $propertyContext;
    protected WinterBootApplication $bootConfig;
    protected ClassResourceScanner $scanner;
    protected array $moduleRegistry = [];
    private bool $built = false;
    // ARC-001: rejects re-entry while a build is already running.
    private bool $building = false;
    protected int $startTime;
    private const CURRENT_HTTP_REQUEST_KEY = 'winterCurrentHttpRequest';
    /** @var ?\WeakReference<HttpRequest> */
    private ?\WeakReference $currentHttpRequest = null;
    private const CURRENT_HTTP_RESPONSE_KEY = 'winterCurrentHttpResponse';
    /** @var ?\WeakReference<ResponseEntity> */
    private ?\WeakReference $currentHttpResponse = null;

    public function __construct(
        protected ApplicationContextData $contextData,
        protected WinterCliArguments $cliArgs
    ) {
        $this->startTime = intval(microtime(true) * 1000);

        $this->scanner = $this->contextData->getScanner();
        $this->resources = $this->contextData->getResources();
        $this->bootConfig = $this->contextData->getBootConfig();
        $this->propertyContext = $this->contextData->getPropertyContext();
        $this->contextData->setPropertyContext($this->propertyContext);
        $this->contextData->setAopRegistry(new AopInterceptorRegistry($this->contextData, $this));

        $this->beanProvider = new WinterBeanProviderContext($this->contextData, $this);
        $this->contextData->setBeanProvider($this->beanProvider);
    }

    public function getCliArgs(): WinterCliArguments {
        return $this->cliArgs;
    }

    public function getCurrentHttpRequest(): ?HttpRequest {
        if ($this->isCoroutine()) {
            $ctx = \Swoole\Coroutine::getContext();
            $ref = $ctx[self::CURRENT_HTTP_REQUEST_KEY] ?? null;
            return $ref instanceof \WeakReference ? $ref->get() : null;
        }
        return $this->currentHttpRequest?->get();
    }

    public function setCurrentHttpRequest(?HttpRequest $request): void {
        // Held weakly: the slot must never pin the request (body, files)
        // in memory beyond the dispatch that owns it. During dispatch the
        // dispatcher frame itself holds the strong reference, so the value
        // stays alive exactly while a request is in flight.
        if ($this->isCoroutine()) {
            $ctx = \Swoole\Coroutine::getContext();
            if ($request === null) {
                unset($ctx[self::CURRENT_HTTP_REQUEST_KEY]);
            } else {
                $ctx[self::CURRENT_HTTP_REQUEST_KEY] = \WeakReference::create($request);
            }
            return;
        }
        $this->currentHttpRequest = $request === null ? null : \WeakReference::create($request);
    }

    public function getCurrentHttpResponse(): ?ResponseEntity {
        if ($this->isCoroutine()) {
            $ctx = \Swoole\Coroutine::getContext();
            $ref = $ctx[self::CURRENT_HTTP_RESPONSE_KEY] ?? null;
            return $ref instanceof \WeakReference ? $ref->get() : null;
        }
        return $this->currentHttpResponse?->get();
    }

    public function setCurrentHttpResponse(?ResponseEntity $response): void {
        // Held weakly, like the request: the slot must never pin the
        // response in memory beyond the dispatch that owns it.
        if ($this->isCoroutine()) {
            $ctx = \Swoole\Coroutine::getContext();
            if ($response === null) {
                unset($ctx[self::CURRENT_HTTP_RESPONSE_KEY]);
            } else {
                $ctx[self::CURRENT_HTTP_RESPONSE_KEY] = \WeakReference::create($response);
            }
            return;
        }
        $this->currentHttpResponse = $response === null ? null : \WeakReference::create($response);
    }

    private function isCoroutine(): bool {
        return extension_loaded('swoole')
            && class_exists(\Swoole\Coroutine::class)
            && \Swoole\Coroutine::getCid() > 0;
    }

    /**
     * Public METHODS
     * -------------------------------------------------
     *
     * @param string $name
     * @return object|null
     */
    public function beanByName(string $name): ?object {
        return $this->beanProvider->beanByName($name);
    }

    public function beanByClass(string $class): ?object {
        return $this->beanProvider->beanByClass($class);
    }

    public function beanByNameClass(string $name, string $class): ?object {
        return $this->beanProvider->beanByNameClass($name, $class);
    }

    public function hasBeanByName(string $name): bool {
        return $this->beanProvider->hasBeanByName($name);
    }

    public function hasBeanByClass(string $class): bool {
        return $this->beanProvider->hasBeanByClass($class);
    }

    public function getProperty(string $name, mixed $default = null): mixed {
        return $this->propertyContext->get($name, $default);
    }

    public function getPropertyStr(string $name, ?string $default = null): string {
        return $this->propertyContext->getStr($name, $default);
    }

    public function getPropertyBool(string $name, ?bool $default = null): bool {
        return $this->propertyContext->getBool($name, $default);
    }

    public function getPropertyInt(string $name, ?int $default = null): int {
        return $this->propertyContext->getInt($name, $default);
    }

    public function getPropertyFloat(string $name, ?float $default = null): float {
        return $this->propertyContext->getFloat($name, $default);
    }

    public function getProperties(): array {
        return $this->propertyContext->getAll();
    }

    public function setProperty(string $name, mixed $value): mixed {
        return $this->propertyContext->set($name, $value);
    }

    /**
     * LOCAL Methods
     * ---------------------------------
     */
    public function buildContext(): void {
        if ($this->built) {
            return;
        }
        // ARC-001: fail fast on re-entry; mark done only on success.
        if ($this->building) {
            throw new IllegalStateException('Application context build is already in progress')
                ->withWinterErrorCode(CoreError::CONTEXT_BUILD_IN_PROGRESS);
        }
        $this->building = true;
        try {
            $this->processResources();

            $this->registerInternals();

            $this->registerHttpExchangeClients();

            $this->registerDataSources();
            $this->registerEvents();

            $this->applyTestBeanOverrides();

            if ($this->bootConfig->eager) {
                $this->eagerLoadBeans();
            }
            $this->built = true;
        } finally {
            $this->building = false;
        }
    }

    /** Framework beans a test double may never replace. */
    private const CORE_BEANS = [ApplicationContext::class, AopInterceptorRegistry::class, ApplicationLogger::class];

    /**
     * 2.4+ (doc 09): points the types replaced by #[TestBean] classes and by
     * WinterTestApplication::boot(beans:) at the test doubles, before any
     * bean is built. A no-op without test doubles; with the gate closed a
     * bean override stops startup (a scanned #[TestBean] already did).
     * Called again by the test runner after the modules loaded.
     *
     * @return int the number of overrides (re)applied now
     */
    public function applyTestBeanOverrides(): int {
        $testBeans = $this->resources->getClassesByAttribute(TestBean::class);
        $overrides = $this->contextData->getTestBeanOverrides();
        if ($testBeans === [] && $overrides === []) {
            return 0;
        }
        if (!$this->contextData->testDoublesEnabled()) {
            throw new WinterException('Bean overrides are allowed only in a WinterTestApplication boot')
                ->withWinterErrorCode(TestError::TEST_DOUBLES_OUTSIDE_TEST_BOOT);
        }
        $seen = [];
        $claim = function (string $key, string $by) use (&$seen): void {
            foreach (self::CORE_BEANS as $core) {
                if (strcasecmp($core, $key) === 0) {
                    throw new WinterException('Test double ' . $by . ' cannot replace framework core bean ' . $key)
                        ->withWinterErrorCode(TestError::CORE_BEAN_NOT_REPLACEABLE);
                }
            }
            $k = strtolower(ltrim($key, '\\'));
            if (isset($seen[$k])) {
                throw new WinterException('Two test doubles replace ' . $key . ': ' . $seen[$k] . ' and ' . $by)
                    ->withWinterErrorCode(TestError::OVERRIDE_INVALID);
            }
            $seen[$k] = $by;
        };
        $applied = 0;
        foreach ($testBeans as $resource) {
            /** @var ClassResource $resource */
            /** @var TestBean $attr */
            $attr = $resource->getAttribute(TestBean::class);
            $cls = $resource->getClass()->getName();
            $claim($attr->replaces, $cls);
            if ($attr->name !== '') {
                $claim($attr->name, $cls);
            }
            if (!$this->beanProvider->hasBeanByClass($attr->replaces)) {
                self::logDebug('TestBean ' . $cls . ' adds a bean for ' . $attr->replaces . ' (no bean provided it)');
            }
            if ($this->beanProvider->replaceBeanProvider($cls, $attr->replaces, $attr->name)) {
                self::logDebug('TestBean ' . $cls . ' replaces ' . $attr->replaces);
                $applied++;
            }
            $this->dropReplacedHttpClient($attr->replaces);
        }
        foreach ($overrides as $key => $bean) {
            $key = (string)$key;
            $claim($key, 'boot(beans:) ' . $bean::class);
            if ($this->beanProvider->overrideBean($key, $bean)) {
                self::logDebug('Bean override ' . $bean::class . ' replaces ' . $key);
                $applied++;
            }
            $this->dropReplacedHttpClient($key);
        }
        return $applied;
    }

    private function dropReplacedHttpClient(string $type): void {
        if (interface_exists($type) && $this->beanProvider->hasBeanByClass(HttpClientGroupRegistry::class)) {
            $this->beanProvider->beanByClass(HttpClientGroupRegistry::class)->removeClient($type);
        }
    }

    private function registerInternals(): void {
        $this->beanProvider->registerInternalBean(
            $this,
            ApplicationContext::class
        );

        $this->beanProvider->registerInternalBean(
            $this->contextData->getAopRegistry(),
            AopInterceptorRegistry::class
        );

        $this->beanProvider->registerInternalBean(
            new ApplicationLogger(),
            ApplicationLogger::class
        );

        $this->beanProvider->registerInternalBean(
            new DefaultResponseRenderer(
                $this->propertyContext->getBool('winter.web.json.prettyPrint', false),
                $this->propertyContext->getBool('winter.web.error.includeCode', true)
            ),
            ResponseRenderer::class,
            false
        );

        // 2.4+: every error code; core enums are registered now, module enums
        // from init(), application #[ErrorCodes] enums at boot step 11.4a.
        $this->beanProvider->registerInternalBean(new ErrorCodeCatalog(), ErrorCodeCatalog::class, false);

        // 2.4+: winter.web.problemdetails.enabled selects RFC 9457 error bodies.
        // An application errorController bean still wins (BeanFinderTrait).
        $problemDetails = ProblemDetailsConfig::fromProperties($this->propertyContext);
        $this->beanProvider->registerInternalBean($problemDetails, ProblemDetailsConfig::class, false);
        // 2.4+ winter.i18n: bundles load at boot (after the error catalog is
        // frozen, before the fork); with i18n off nothing is read or resolved.
        $i18n = \dev\winterframework\i18n\I18nConfig::fromProperties($this->propertyContext);
        $contextData = $this->contextData;
        $messages = new \dev\winterframework\i18n\BundleMessageSource($i18n, $i18n->enabled
            ? fn() => \dev\winterframework\i18n\BundleLoader::load($i18n, $contextData->getBootConfig()->configDirectory,
                $this->beanByClass(ErrorCodeCatalog::class))
            : null);
        $locales = new \dev\winterframework\i18n\LocaleContext($i18n, null, $this);
        $this->beanProvider->registerInternalBean($i18n, \dev\winterframework\i18n\I18nConfig::class, false);
        $this->beanProvider->registerInternalBean($messages, \dev\winterframework\i18n\MessageSource::class, false);
        $this->beanProvider->registerInternalBean($locales, \dev\winterframework\i18n\LocaleContext::class, false);
        $errorBody = ErrorBodyConfig::fromProperties($this->propertyContext,
            $i18n->enabled ? new \dev\winterframework\core\web\error\ErrorLocalizer($messages, $locales) : null);
        \dev\winterframework\exception\code\ErrorCodeSettings::configure(
            $errorBody->includeCode,
            $this->propertyContext->getBool('winter.logging.errorCodePrefix', true)
        );
        $this->beanProvider->registerInternalBean($errorBody, ErrorBodyConfig::class, false);
        $this->beanProvider->registerInternalBean(
            $problemDetails->enabled
                ? new ProblemDetailErrorController(null, $problemDetails, $errorBody)
                : new DefaultErrorController($errorBody),
            ErrorController::class,
            false
        );

        $this->beanProvider->registerInternalBean(
            new DefaultWebMvcConfigurer(),
            WebMvcConfigurer::class,
            false
        );

        $cacheManager = new DefaultCacheManager();
        $this->beanProvider->registerInternalBean(
            $cacheManager,
            CacheManager::class,
            false
        );

        $this->beanProvider->registerInternalBean(
            new SimpleCacheResolver($cacheManager),
            CacheResolver::class,
            false
        );

        $this->beanProvider->registerInternalBean(
            new SimpleKeyGenerator(),
            KeyGenerator::class,
            false
        );

        $this->beanProvider->registerInternalBean(
            new DefaultLockManager(),
            LockManager::class,
            false
        );

        // 2.4+: declarative validation, configured from winter.web.validation.*.
        $validator = DefaultValidator::fromProperties($this, $this->propertyContext);
        $this->beanProvider->registerInternalBean($validator, Validator::class, false);
        $this->beanProvider->registerInternalBean($validator, DefaultValidator::class, false);

        // Spring-style HTTP client, autowirable everywhere. overwrite=false so
        // an application-defined RestTemplate @Bean always wins over this one
        // (internals are registered after user beans, see buildContext()).
        $restTemplate = new RestTemplate(
            timeout: $this->propertyContext->getFloat(
                'winter.rest.timeout',
                RestTemplate::DEFAULT_TIMEOUT
            ),
            connectTimeout: $this->propertyContext->getFloat(
                'winter.rest.connect-timeout',
                RestTemplate::DEFAULT_CONNECT_TIMEOUT
            ),
        );
        $restTemplate->setStreamIdleTimeout($this->propertyContext->getFloat(
            'winter.rest.stream-idle-timeout',
            RestTemplate::DEFAULT_STREAM_IDLE_TIMEOUT
        ));
        // 2.4+: winter.rest.api-version.* (doc 10 client side).
        $apiVersionConfig = [];
        foreach ($this->propertyContext->getAll() as $key => $value) {
            if (str_starts_with((string)$key, 'winter.rest.api-version.')) {
                $apiVersionConfig[substr((string)$key, strlen('winter.rest.api-version.'))] = $value;
            }
        }
        if ($apiVersionConfig !== []) {
            ApiVersionInserter::configure($restTemplate, $apiVersionConfig, 'winter.rest.api-version');
        }
        $this->beanProvider->registerInternalBean($restTemplate, RestTemplate::class, false);

        // 2.4+: winter.ai.* (ChatModel, ChatClient); nothing without winter.ai.
        \dev\winterframework\ai\AiAutoConfiguration::register($this->propertyContext, $this->beanProvider, $this);

        $this->beanProvider->registerInternalBean(
            new IdleCheckRegistry(),
            IdleCheckRegistry::class,
            false
        );

        $this->registerPrometheusBeans();
        $this->registerMultiTenantDataSources();
    }

    /**
     * 2.4+: every #[HttpExchange] interface becomes a lazy bean (by interface
     * and by name). Its definition is checked and its proxy class generated
     * and loaded now, in the master before the fork; groups are built later by
     * HttpClientGroupRegistry::buildAll() (after the modules loaded).
     */
    private function registerHttpExchangeClients(): void {
        $classes = $this->contextData->getResources()->getClassesByAttribute(HttpExchange::class);
        if ($classes === []) {
            return;
        }
        $props = $this->propertyContext;
        $property = static fn(string $key): mixed => $props->has($key) ? $props->get($key) : null;
        $appClass = $this->contextData->getBootApp()->getClass()->getName();
        $dir = trim((string)$props->get(HttpClientGroupRegistry::PREFIX . 'proxyDir', ''));
        $store = new ProxyFileStore(
            $dir !== '' ? rtrim($dir, '/') : ProxyFileStore::defaultDir($appClass),
            (string)$props->get(HttpClientGroupRegistry::PREFIX . 'proxyMode', ProxyFileStore::MODE_AUTO)
        );
        $registry = new HttpClientGroupRegistry($props);
        $factory = new HttpExchangeClientFactory($registry, $this);
        $names = [];
        $definitions = [];
        foreach ($classes as $class) {
            $definition = ExchangeMethodFactory::forInterface($class->getClass()->getName(), $property);
            if (isset($names[$definition->beanName])) {
                throw new WinterException('HTTP clients ' . $names[$definition->beanName] . ' and ' . $definition->interface
                    . ' both use the bean name "' . $definition->beanName . '"; set name: on one of them')
                    ->withWinterErrorCode(HttpClError::BEAN_NAME_CLASH);
            }
            $names[$definition->beanName] = $definition->interface;
            if ($this->beanProvider->hasBeanByClass($definition->interface)
                || $this->beanProvider->hasBeanByName($definition->beanName)) {
                throw new WinterException('HTTP client ' . $definition->interface . ': a bean already provides this'
                    . ' interface or the name "' . $definition->beanName . '"; set name: or remove the other bean')
                    ->withWinterErrorCode(HttpClError::BEAN_NAME_CLASH);
            }
            $definitions[] = $definition;
        }
        foreach ($definitions as $definition) {
            $proxy = ProxyGenerator::generate($definition->interface);
            $store->load($proxy);
            $registry->addClient($definition, $proxy->className, $proxy->fileName);
            $this->beanProvider->registerInternalBeanMethod(
                $definition->beanName,
                $definition->interface,
                $factory,
                'create',
                [$definition->interface],
                false
            );
        }
        $this->beanProvider->registerInternalBean($registry, HttpClientGroupRegistry::class, false);
    }

    private function registerMultiTenantDataSources(): void {
        if (!$this->propertyContext->has('multitenant-datasource')) {
            return;
        }

        $mts = $this->propertyContext->get('multitenant-datasource');
        if (!is_array($mts) || empty($mts)) {
            return;
        }

        foreach ($mts as $mtDs) {
            if (!isset($mtDs['name'])) {
                throw new WinterException('multitenant-datasource DataSource configured without "name" parameter')
                    ->withWinterErrorCode(PdbcError::MT_DATASOURCE_NAME_MISSING);
            }
            if (!isset($mtDs['providerClass'])) {
                throw new WinterException('multitenant-datasource DataSource configured without "providerClass" parameter')
                    ->withWinterErrorCode(PdbcError::MT_PROVIDER_CLASS_MISSING);
            }

            if (!class_exists($mtDs['providerClass'], true)) {
                throw new ClassNotFoundException('multitenant-datasource providerClass does not exist "'
                    . $mtDs['providerClass'] . '"')->withWinterErrorCode(PdbcError::MT_PROVIDER_CLASS_NOT_FOUND);
            }

            TypeAssert::objectOfIsA(
                $mtDs['providerClass'],
                TenantDataSourceProvider::class,
                'multitenant-datasource "providerClass" must be derived from ' . TenantDataSourceProvider::class
            );

            $providerClass = $mtDs['providerClass'];

            $mtManager = new MultiTenantManager($providerClass, $this);
            $this->beanProvider->registerInternalBean(
                $mtManager,
                MultiTenantManager::class, 
                true,
                $mtDs['name'] . '-manager'
            );
        }
    }

    /**
     * 2.4+: #[EventListener] methods and the ApplicationEventPublisher bean.
     * Listener beans are resolved at publish time; the outbox store (and its
     * DataSource) on the first durable publish.
     */
    private function registerEvents(): void {
        $config = EventsConfig::fromProperties($this->propertyContext);
        $registry = new EventListenerRegistry();
        $resources = $this->contextData->getResources();
        $registry->setLoader(function (EventListenerRegistry $registry) use ($resources, $config): void {
            $seen = [];
            foreach ($resources->getClassesByAttribute(EventListener::class) as $clsRes) {
                $clsName = $clsRes->getClass()->getName();
                if (isset($seen[$clsName])) {
                    continue;
                }
                $seen[$clsName] = true;
                foreach ($clsRes->getMethods() as $methodRes) {
                    $attr = $methodRes->getAttribute(EventListener::class);
                    if ($attr instanceof EventListener) {
                        $registry->add(new \ReflectionMethod($clsName, $methodRes->getMethod()->getName()), $attr);
                    }
                }
            }
            if ($registry->hasDurable() && !$config->outboxEnabled) {
                throw new AnnotationException('#[EventListener(durable: true)] needs winter.events.outbox.enabled: '
                    . implode(', ', $registry->durableIds()))->withWinterErrorCode(EventError::OUTBOX_DISABLED);
            }
        });
        $outbox = null;
        if ($config->outboxEnabled) {
            $dsCount = count((array)($this->propertyContext->has('datasource') ? $this->propertyContext->get('datasource') : []));
            if ($dsCount > 1) {
                self::logInfo('Outbox rows are written on DataSource "' . ($config->dataSource ?: 'primary')
                    . '": they join only transactions on that DataSource');
            }
            $outbox = fn() => new OutboxStore($config->dataSource !== ''
                ? $this->beanByName($config->dataSource) : $this->beanByClass(DataSource::class), $config);
        }
        $this->beanProvider->registerInternalBean($config, EventsConfig::class, false);
        $this->beanProvider->registerInternalBean($registry, EventListenerRegistry::class, false);
        $this->beanProvider->registerInternalBean(
            new DefaultApplicationEventPublisher($this, $registry, $config, $outbox),
            ApplicationEventPublisher::class,
            false
        );
    }

    private function registerDataSources(): void {
        if (!$this->propertyContext->has('datasource')) {
            return;
        }

        $ds = $this->propertyContext->get('datasource');
        if (!is_array($ds) || empty($ds)) {
            return;
        }

        $dsBuilder = new DataSourceBuilder($this, $this->contextData, $ds);
        foreach ($dsBuilder->getDataSourceConfig() as $beanName => $config) {
            if ($this->hasBeanByName($beanName)) {
                throw new NoUniqueBeanDefinitionException(
                    'DataSource creation failed, '
                        . 'due to no qualifying bean with name '
                        . "'$beanName' available: expected single matching bean but found multiple "
                        . DataSource::class
                );
            }

            $this->beanProvider->registerInternalBeanMethod(
                $beanName,
                $config->isPrimary() ? DataSource::class : '',
                $dsBuilder,
                $config->isPrimary() ? 'getPrimaryDataSource' : 'getDataSource',
                $config->isPrimary() ? [] : ['name' => $beanName],
                false
            );

            // ARC-002: each datasource gets its own named txn/template beans.
            $this->beanProvider->registerInternalBeanMethod(
                $beanName . DataSourceBuilder::TXN_SUFFIX,
                '',
                $dsBuilder,
                'getTransactionManager',
                ['name' => $beanName . DataSourceBuilder::TXN_SUFFIX],
                false
            );

            $this->beanProvider->registerInternalBeanMethod(
                $beanName . DataSourceBuilder::TEMPLATE_SUFFIX,
                '',
                $dsBuilder,
                'getPdbcTemplate',
                ['name' => $beanName . DataSourceBuilder::TEMPLATE_SUFFIX],
                false
            );
        }

        if (
            !$this->hasBeanByClass(PdbcTemplate::class)
            && !$this->hasBeanByClass(PdoTemplateProvider::class)
        ) {
            $this->addClass(PdoTemplateProvider::class);
        }

        $this->beanProvider->registerInternalBeanMethod(
            '',
            PlatformTransactionManager::class,
            $dsBuilder,
            'getPrimaryTransactionManager',
            [],
            false
        );
    }

    private function eagerLoadBeans(): void {
        foreach ($this->beanProvider->getBeanClassFactory() as $beanClass => $list) {
            foreach ($list as $beanSubClass => $beanProvider) {
                // 2.4+: the real bean a test double replaced is never built eagerly.
                if ($beanSubClass === $beanClass && !$this->beanProvider->isReplacedByTestDouble($beanProvider)) {
                    $this->beanProvider->beanByClass($beanClass);
                }
            }
        }
    }

    private function processResources(): void {
        foreach ($this->resources as $resource) {
            $this->processClassResource($resource);
        }
    }

    private function processClassResource(ClassResource $resource): void {
        // 2.4+: an enum is never a bean; it is scanned only for markers such
        // as #[ErrorCodes] (registered at boot step 11.4a). Before 2.4 an
        // enum with a stereotype failed boot here as "cannot be Instantiable".
        if ($resource->getClass()->isEnum()) {
            return;
        }
        // 2.4+: a #[StereoTyped] class is an attribute definition, found so its
        // uses are scanned; it is never a bean. Before 2.4 one whose constructor
        // needs an argument failed boot as "cannot instantiate this class".
        if ($resource->getAttribute(StereoTyped::class) !== null) {
            return;
        }
        // 2.4+: a DTO whose only class attribute is the OpenAPI #[Schema]
        // is documentation, never a bean.
        if ($resource->getAttribute(Schema::class) !== null && self::onlySchemaAttribute($resource)) {
            return;
        }
        // 2.4+: an #[HttpExchange] interface is registered by
        // registerHttpExchangeClients() with a generated implementation.
        if ($resource->getAttribute(HttpExchange::class) !== null) {
            return;
        }
        $this->beanProvider->addProviderClass($resource);

        $table = $resource->getAttribute(Table::class);
        if ($table) {
            EntityRegistry::putEntity($resource);
        }
    }

    private static function onlySchemaAttribute(ClassResource $resource): bool {
        // Every class attribute the scanner collected (framework, module and
        // application stereotypes alike) must be #[Schema].
        foreach ($resource->getAttributes() as $attr) {
            if (!$attr instanceof Schema) {
                return false;
            }
        }
        return true;
    }

    public function addClass(string $class): ClassResource {
        if ($this->resources->offsetGet($class) != null) {
            return $this->resources->offsetGet($class);
        }
        $clsResource = $this->scanner->scanClass(
            $class,
            $this->contextData->getAttributesToScan()
        );
        $this->resources[] = $clsResource;

        if (!$this->hasBeanByClass($class)) {
            $this->processClassResource($clsResource);
        }

        return $clsResource;
    }

    public function hasModule(string $moduleName): bool {
        return isset($this->moduleRegistry[$moduleName]);
    }

    public function addModule(string $moduleName, Module $module): void {
        $this->moduleRegistry[$moduleName] = $module;
    }

    public function getModule(string $moduleName): Module {
        if (!isset($this->moduleRegistry[$moduleName])) {
            throw new ModuleException('Could not find module ' . json_encode($moduleName));
        }
        return $this->moduleRegistry[$moduleName];
    }

    public function getModules(): array {
        return array_keys($this->moduleRegistry);
    }

    protected function registerPrometheusBeans(): void {

        $adapterBean = $this->getPropertyStr('winter.prometheus.bean', '');
        $adapterClass = $this->getPropertyStr('winter.prometheus.beanClass', '');
        $providerClass = $this->getPropertyStr(
            'winter.prometheus.metricProvider',
            DefaultPrometheusMetricProvider::class
        );

        if (!$adapterBean && !$adapterClass) {
            $port = $this->getPropertyInt('winter.kv.port', 0);;
            if ($port > 0) {
                $adapterClass = KvAdapter::class;
            } else {
                $adapterClass = NoAdapter::class;
            }
        }

        $this->contextData->getBeanProvider()->registerInternalBean(
            new PrometheusMetricRegistry(
                $this,
                $adapterBean,
                $adapterClass,
                $providerClass
            ),
            PrometheusMetricRegistry::class,
            false
        );
    }
}
