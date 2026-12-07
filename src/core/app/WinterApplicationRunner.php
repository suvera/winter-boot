<?php

declare(strict_types=1);

namespace dev\winterframework\core\app;

use dev\winterframework\event\EventListenerRegistry;
use dev\winterframework\web\client\exchange\HttpClientGroupRegistry;
use dev\winterframework\resilience\concurrent\ConcurrencyLimiterRegistry;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerRegistry;
use dev\winterframework\resilience\ratelimit\RateLimiterRegistry;
use dev\winterframework\resilience\shedding\LoadShedder;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\retry\RetryTemplate;
use dev\winterframework\util\SerializationUtil;
use Cascade\Cascade;
use Composer\InstalledVersions;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\core\context\ShutDownRegistry;
use dev\winterframework\core\context\WinterApplicationContext;
use dev\winterframework\core\context\WinterPropertyContext;
use dev\winterframework\core\aop\NativeAopDriver;
use dev\winterframework\core\web\config\InterceptorRegistry;
use dev\winterframework\exception\code\CoreError;
use dev\winterframework\exception\ModuleException;
use dev\winterframework\exception\NotWinterApplicationException;
use dev\winterframework\exception\WinterException;
use dev\winterframework\io\file\DirectoryScanner;
use dev\winterframework\io\timer\IdleCheckRegistry;
use dev\winterframework\reflection\StereoTypeGuard;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\reflection\Psr4Namespace;
use dev\winterframework\reflection\Psr4Namespaces;
use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\cache\EnableCaching;
use dev\winterframework\stereotype\Module;
use dev\winterframework\stereotype\OnApplicationReady;
use dev\winterframework\stereotype\task\EnableAsync;
use dev\winterframework\stereotype\task\EnableScheduling;
use dev\winterframework\stereotype\txn\EnableTransactionManagement;
use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\type\StringSet;
use dev\winterframework\type\TypeAssert;
use dev\winterframework\util\log\LoggerManager;
use dev\winterframework\util\log\WinterConsoleLogFormatter;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\util\PropertyLoader;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\ProcessIdProcessor;
use dev\winterframework\exception\code\ErrorCatalogBootstrap;
use dev\winterframework\exception\code\ErrorCodeCatalog;

abstract class WinterApplicationRunner {
    use Wlf4p;

    public const VERSION_FILE = 'VERSION.txt';
    public const PACKAGE_NAME = 'suvera/winter-boot';

    protected WinterApplicationContext $applicationContext;
    protected ClassResource $bootApp;
    protected WinterBootApplication $bootConfig;
    protected ApplicationContextData $appCtxData;
    protected ClassResourceScanner $scanner;
    protected ClassResources $resources;
    protected Psr4Namespaces $scanNamespaces;
    protected PropertyContext $propertyCtx;
    protected StringSet $attributesToScan;
    protected Logger $console;
    protected string $configDir = '';
    protected WinterCliArguments $args;

    public function __construct() {
        global $argv;
        $this->scanner = ClassResourceScanner::getDefaultScanner();

        $this->args = new WinterCliArguments();
        $configDir = $this->args->getConfigDir();
        if ($configDir) {
            $this->configDir = $configDir;
        }

        // Initialize with a basic logger in case buildApplicationLogger doesn't run
        $this->console = new Logger('winter_console_logger');
        $this->console->pushHandler(new StreamHandler('php://stdout', Level::Info));
    }

    /**
     * winter.security.unserialize.allowedClasses: list of classes stores may
     * rebuild (sessions, shared cache/queue). Absent keeps any class allowed.
     */
    private function configureUnserialize(): void {
        $key = 'winter.security.unserialize.allowedClasses';
        if (!$this->propertyCtx->has($key)) {
            return;
        }
        $value = $this->propertyCtx->get($key);
        if (is_string($value)) {
            $value = array_values(array_filter(array_map('trim', explode(',', $value))));
        }
        SerializationUtil::setAllowedClasses(is_array($value) ? $value : (bool)$value);
    }

    public function getBootVersion(): string {
        $file = @file_get_contents(dirname(dirname(dirname(__DIR__))) . '/' . self::VERSION_FILE);
        $installed = null;
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE_NAME)) {
            $installed = InstalledVersions::getPrettyVersion(self::PACKAGE_NAME);
        }
        return self::resolveBootVersion($installed, is_string($file) ? $file : '');
    }

    /**
     * The Composer-installed release tag wins over VERSION.txt: releases up
     * to 2.1.0 were tagged with a stale file, so the banner showed the wrong
     * version. Dev installs (dev-master, branch aliases) have no release tag
     * and fall back to the file.
     */
    public static function resolveBootVersion(?string $installed, string $fileVersion): string {
        if ($installed !== null && preg_match('/^v?([0-9]+\.[0-9]+\.[0-9]+(?:[-+.][0-9A-Za-z.\-]+)?)$/', $installed, $m)) {
            return $m[1];
        }
        $fileVersion = trim($fileVersion);
        return $fileVersion !== '' ? $fileVersion : 'unknown';
    }

    public final function run(string $appClass): void {
        // Single winter_boot capability gate for the whole framework: the
        // extension is mandatory since 2.1.0, and every other call site
        // assumes it is present once boot passes this point.
        if (!extension_loaded('winter_boot')) {
            throw new WinterException(
                "The 'winter_boot' PHP extension is required since 2.1.0 but is not loaded. "
                . 'Use the official Docker image (it ships the extension) or build it from the '
                . 'php-ext directory and enable it in your PHP configuration.'
            )->withWinterErrorCode(CoreError::MISSING_EXTENSION);
        }
        NativeAopDriver::setNativeActive(true);

        $this->bootApp = $this->buildBootApp($appClass);
        $this->processBootConfig();

        $this->propertyCtx = new WinterPropertyContext(
            $this->bootConfig->configDirectory,
            $this->bootConfig->profile
        );
        $this->customizePropertyContext($this->propertyCtx);

        $this->buildApplicationLogger(
            $this->bootConfig->configDirectory,
            $this->bootConfig->profile
        );
        $this->configureUnserialize();
        self::logInfo('Starting Application ' . $this->bootApp->getClass()->getShortName());
        $this->showBanner();

        $this->scanAppNamespaces();

        $this->appCtxData = $this->buildApplicationContextData();
        $this->onApplicationContextData($this->appCtxData);
        $this->applicationContext = new WinterApplicationContext($this->appCtxData, $this->args);

        NativeAopDriver::boot(
            $this->appCtxData->getAopRegistry(),
            $this->applicationContext
        );

        $this->buildAppContext();

        $this->startBootApp();
    }

    /**
     * 2.4+ boot hook, right after the property context is built: subclasses
     * may set() single keys on it (test boots). Never replace or wrap it.
     */
    protected function customizePropertyContext(WinterPropertyContext $propertyCtx): void {
    }

    /**
     * 2.4+ boot hook, right after the context data is built and before the
     * application context exists (headless flag, test-doubles gate).
     */
    protected function onApplicationContextData(ApplicationContextData $data): void {
    }

    protected function buildBootApp(string $appClass): ClassResource {
        $resource = $this->scanner->scanClass(
            $appClass,
            StringSet::ofValues(
                WinterBootApplication::class,
                EnableCaching::class,
                EnableTransactionManagement::class,
                EnableAsync::class,
                EnableScheduling::class
            )
        );

        if ($resource == null) {
            throw new NotWinterApplicationException(
                "Could not find WinterBootApplication for class '$appClass'"
            );
        }
        return $resource;
    }

    protected function startBootApp(): void {
        $appClass = $this->bootApp->getClass()->getName();
        $this->applicationContext->addClass($appClass);
        $this->applicationContext->beanByClass($appClass);

        $this->registerResilience();

        $this->loadModules();

        // A headless boot builds no stores and no client groups: those may
        // resolve beans that connect, and a tool does not call through them.
        if (!$this->appCtxData->isHeadless()) {
            $this->finishResilience();
            $this->buildHttpClientGroups();
        }

        $this->finishErrorCatalog();

        // 2.4+ winter.i18n: read the message bundles now; a broken bundle stops startup.
        if ($this->applicationContext->hasBeanByClass(\dev\winterframework\i18n\MessageSource::class)) {
            $messages = $this->applicationContext->beanByClass(\dev\winterframework\i18n\MessageSource::class);
            if ($messages instanceof \dev\winterframework\i18n\BundleMessageSource) {
                $messages->load();
            }
        }

        // 2.4+: collect #[EventListener] methods now that modules added their
        // classes; an invalid listener stops startup here.
        if ($this->applicationContext->hasBeanByClass(EventListenerRegistry::class)) {
            $this->applicationContext->beanByClass(EventListenerRegistry::class)->all();
        }

        $this->runBootApp();
    }

    /**
     * Boot step 11.4a (2.4+): register the application's #[ErrorCodes] enums
     * after the modules' own, then freeze the catalog before the server
     * starts, so workers inherit it read-only. A bad code fails startup.
     */
    protected function finishErrorCatalog(): void {
        ErrorCatalogBootstrap::finish(
            $this->applicationContext->beanByClass(ErrorCodeCatalog::class),
            $this->appCtxData->getResources()
        );
    }

    /**
     * Retry and concurrency-limit beans (2.4+), for web and CLI apps. The
     * registries validate every #[Retryable]/#[ConcurrencyLimit] now, so
     * a bad setting fails startup. Pure configuration, no I/O.
     */
    private function registerResilience(): void {
        $ctx = $this->applicationContext;
        foreach ([RetryPolicyRegistry::class, RetryTemplate::class, ConcurrencyLimiterRegistry::class,
            RateLimiterRegistry::class, CircuitBreakerRegistry::class, LoadShedder::class] as $cls) {
            $ctx->addClass($cls);
        }
        $resources = $this->appCtxData->getResources();
        $props = $this->appCtxData->getPropertyContext();
        $ctx->beanByClass(RetryPolicyRegistry::class)->configure($resources, $props, $ctx);
        $ctx->beanByClass(ConcurrencyLimiterRegistry::class)->configure($resources, $props);
        $ctx->beanByClass(RateLimiterRegistry::class)->configure($resources, $props);
        $ctx->beanByClass(CircuitBreakerRegistry::class)->configure($resources, $props);
        $ctx->beanByClass(LoadShedder::class)->configure($props, $ctx);
    }

    /**
     * Rate-limit stores (2.4+), after the modules registered theirs: a
     * limiter without a usable store fails startup here. Creates the pod's
     * Swoole\Table in this (master) process, before any worker forks.
     */
    private function finishResilience(): void {
        $this->applicationContext->beanByClass(RateLimiterRegistry::class)->finish($this->applicationContext);
        $this->applicationContext->beanByClass(CircuitBreakerRegistry::class)->finish($this->applicationContext);
    }

    /**
     * 2.4+: builds, validates and freezes the #[HttpExchange] client groups in
     * the master after the modules loaded (configurers may use module beans),
     * so a bad group stops startup and workers inherit them read-only.
     */
    private function buildHttpClientGroups(): void {
        $ctx = $this->applicationContext;
        if ($ctx->hasBeanByClass(HttpClientGroupRegistry::class)) {
            $ctx->beanByClass(HttpClientGroupRegistry::class)->buildAll($ctx, $this->appCtxData->getResources());
        }
    }

    protected function buildAppContext(): void {
        $this->applicationContext->buildContext();
    }

    private function buildApplicationContextData(): ApplicationContextData {

        $data = new ApplicationContextData();
        $data->setScanner($this->scanner);
        $data->setBootApp($this->bootApp);
        $data->setBootConfig($this->bootConfig);
        $data->setResources($this->resources);
        $data->setPropertyContext($this->propertyCtx);
        $data->setAttributesToScan($this->attributesToScan);
        $data->setShutDownRegistry(new ShutDownRegistry());
        $data->setInterceptorRegistry(new InterceptorRegistry());

        return $data;
    }

    private function processBootConfig(): void {
        /** @var WinterBootApplication $bootConfig */
        $bootConfig = $this->bootApp->getAttribute(WinterBootApplication::class);
        if (!empty($this->configDir)) {
            $bootConfig->configDirectory = [$this->configDir];
        }
        if (empty($bootConfig->configDirectory)) {
            throw new WinterException('configDirectory is empty for application '
                . ReflectionUtil::getFqName($this->bootApp))
                ->withWinterErrorCode(CoreError::BOOT_APP_INCOMPLETE, ['name' => 'configDirectory']);
        }
        TypeAssert::stringArray(
            $bootConfig->configDirectory,
            ' configDirectory is not configured well, please follow documentation'
        );

        if (empty($bootConfig->scanNamespaces)) {
            throw new WinterException('scanNamespaces is empty for application '
                . ReflectionUtil::getFqName($this->bootApp))
                ->withWinterErrorCode(CoreError::BOOT_APP_INCOMPLETE, ['name' => 'scanNamespaces']);
        }

        $this->scanNamespaces = Psr4Namespaces::ofValues();
        foreach ($bootConfig->scanNamespaces as $nsRow) {
            TypeAssert::array(
                $nsRow,
                ' scanNamespaces is not configured well, please follow documentation'
            );
            TypeAssert::string(
                $nsRow[0],
                ' scanNamespaces is not configured well, please follow documentation'
            );
            TypeAssert::string(
                $nsRow[1],
                ' scanNamespaces is not configured well, please follow documentation'
            );

            $this->scanNamespaces[] = new Psr4Namespace($nsRow[0], $nsRow[1]);
        }

        TypeAssert::stringArray(
            $bootConfig->scanExcludeNamespaces,
            ' scanExcludeNamespaces is not configured well, please follow documentation'
        );

        $this->bootConfig = $bootConfig;
    }

    private function scanAppNamespaces(): void {
        if (!isset($this->resources)) {
            $this->initModules();

            $this->findAttributesToScan();

            // 2.4+ (README P8): an attribute of a module that is not enabled fails boot.
            $this->scanner->setStereoTypeGuard($this->stereoTypeGuard());
            try {
                $this->resources = $this->scanner->scan(
                    $this->nameSpacesToScan($this->scanNamespaces),
                    $this->attributesToScan,
                    $this->bootConfig->autoload,
                    $this->bootConfig->scanExcludeNamespaces
                );
            } finally {
                $this->scanner->setStereoTypeGuard(null);
            }
        }

        //print_r($this->resources);
    }

    private function stereoTypeGuard(): StereoTypeGuard {
        $enabled = [];
        foreach ($this->validatedModuleDefs() as $moduleDef) {
            if (!empty($moduleDef['enabled'])) {
                $enabled[] = $moduleDef['module'];
            }
        }
        $allowInert = $this->propertyCtx->get('winter.stereotypes.allowInert', []);
        return new StereoTypeGuard(
            $enabled,
            is_array($allowInert) ? $allowInert : [(string)$allowInert],
            $this->bootConfig->profile
        );
    }

    private function nameSpacesToScan(Psr4Namespaces $ns): Psr4Namespaces {
        return $ns;
    }

    private function findAttributesToScan(): void {
        $this->attributesToScan = $this->scanner->getDefaultStereoTypes();

        if ($this->bootApp->getAttribute(EnableCaching::class) != null) {
            $cacheTypes = array_keys(
                DirectoryScanner::scanForPhpClasses(
                    dirname(dirname(__DIR__)) . '/cache/stereotype',
                    'dev\\winterframework\\cache\\stereotype'
                )
            );
            $this->attributesToScan->addAll($cacheTypes);
        }

        if ($this->bootApp->getAttribute(EnableTransactionManagement::class) != null) {
            $cacheTypes = array_keys(
                DirectoryScanner::scanForPhpClasses(
                    dirname(dirname(__DIR__)) . '/txn/stereotype',
                    'dev\\winterframework\\txn\\stereotype'
                )
            );
            $this->attributesToScan->addAll($cacheTypes);
        }

        if ($this->bootApp->getAttribute(EnableAsync::class) != null) {
            $cacheTypes = array_keys(
                DirectoryScanner::scanForPhpClasses(
                    dirname(dirname(__DIR__)) . '/task/async/stereotype',
                    'dev\\winterframework\\task\\async\\stereotype'
                )
            );
            $this->attributesToScan->addAll($cacheTypes);
        }

        if ($this->bootApp->getAttribute(EnableScheduling::class) != null) {
            $cacheTypes = array_keys(
                DirectoryScanner::scanForPhpClasses(
                    dirname(dirname(__DIR__)) . '/task/scheduling/stereotype',
                    'dev\\winterframework\\task\\scheduling\\stereotype'
                )
            );
            $this->attributesToScan->addAll($cacheTypes);
        }

        // Resilience attributes (2.4+) need no @Enable annotation.
        $this->attributesToScan->addAll(array_keys(
            DirectoryScanner::scanForPhpClasses(
                dirname(dirname(__DIR__)) . '/resilience/stereotype',
                'dev\\winterframework\\resilience\\stereotype'
            )
        ));

        $propCtx = $this->propertyCtx;
        if ($propCtx->getBool('management.endpoints.enabled', false)) {
            $cacheTypes = array_keys(
                DirectoryScanner::scanForPhpClasses(
                    dirname(dirname(__DIR__)) . '/actuator/stereotype',
                    'dev\\winterframework\\actuator\\stereotype'
                )
            );
            $this->attributesToScan->addAll($cacheTypes);
        }
    }

    // ARC-009: module entries fail fast with config location, never raw offsets.
    private function validatedModuleDefs(): array {
        $modules = $this->propertyCtx->get('modules', []);
        if (!is_array($modules)) {
            throw new ModuleException("Invalid 'modules' configuration: expected a list of entries");
        }
        foreach ($modules as $index => $moduleDef) {
            if (!is_array($moduleDef) || !isset($moduleDef['module'])
                || !is_string($moduleDef['module']) || trim($moduleDef['module']) === '') {
                throw new ModuleException(
                    "Invalid module entry at 'modules[$index]': 'module' must be a non-empty class name");
            }
            if (!empty($moduleDef['enabled']) && !class_exists($moduleDef['module'])) {
                throw new ModuleException(
                    "Module class '{$moduleDef['module']}' at 'modules[$index]' does not exist");
            }
        }
        return $modules;
    }

    protected function loadModules() {
        $modules = $this->validatedModuleDefs();
        foreach ($modules as $moduleDef) {
            if (empty($moduleDef['enabled'])) {
                continue;
            }
            $clsRef = $this->applicationContext->addClass($moduleDef['module']);

            /** @var Module $module */
            $module = $clsRef->getAttribute(Module::class);

            if ($module) {
                $module->setConfig($moduleDef);

                $obj = $this->applicationContext->beanByClass($module->getClassName());

                $this->applicationContext->addModule($module->getClassName(), $module);

                if ($module->initMethod) {
                    $obj->{$module->initMethod}($this->applicationContext, $this->appCtxData);
                }

                self::logInfo("Module [ $module->title ] loaded. ");
            }
        }
    }

    protected function initModules() {
        $modules = $this->validatedModuleDefs();
        foreach ($modules as $index => $moduleDef) {
            if (empty($moduleDef['enabled'])) {
                continue;
            }

            $clsRef = RefKlass::getInstance($moduleDef['module']);

            /** @var Module $module */
            $attrs = $clsRef->getAttributes(Module::class);

            if ($attrs) {
                $module = ReflectionUtil::createAttribute($attrs[0], $clsRef);

                self::logInfo("Module [ $module->title ] loading.");

                foreach ($module->namespaces as $nsIndex => $nsRow) {
                    // ARC-009: namespace tuples must be [prefix, path] pairs.
                    if (!is_array($nsRow) || !isset($nsRow[0], $nsRow[1])
                        || !is_string($nsRow[0]) || !is_string($nsRow[1])) {
                        throw new ModuleException(
                            "Invalid namespaces entry at 'modules[$index]' #$nsIndex: expected [prefix, path]");
                    }
                    $this->scanNamespaces[] = new Psr4Namespace($nsRow[0], $nsRow[1]);
                }
            }
        }
    }

    private function buildApplicationLogger(array $configDirs, ?string $profile = null): void {
        $suffix = (isset($profile) && strlen($profile) ? '-' . $profile : '');
        $logFiles = [
            'logger' . $suffix . '.yml',
            'logger' . '.yml',
        ];

        $data = null;
        foreach ($logFiles as $logFile) {
            $configFiles = DirectoryScanner::scanFileInDirectories($configDirs, $logFile);

            foreach ($configFiles as $configFile) {
                $data = PropertyLoader::loadLogging($configFile);
                break 2;
            }
        }

        if (empty($data)) {
            // Initialize with default console logger when no config is found
            $defaultData = [
                'loggers' => [
                    'winter_console_logger' => [
                        'handlers' => ['winter_consoled'],
                        'processors' => ['winter_pid_processor']
                    ]
                ],
                'formatters' => [
                    'winter_console_formatter' => [
                        'class' => WinterConsoleLogFormatter::class,
                        'format' => "%datetime% [%extra.process_id%] [%level_name%] - %message%\n"
                    ]
                ],
                'handlers' => [
                    'winter_consoled' => [
                        'class' => StreamHandler::class,
                        'level' => 'INFO',
                        'formatter' => 'winter_console_formatter',
                        'processors' => ['winter_pid_processor'],
                        'stream' => 'php://stdout'
                    ]
                ],
                'processors' => [
                    'winter_pid_processor' => [
                        'class' => ProcessIdProcessor::class
                    ]
                ]
            ];

            LoggerManager::buildInstance($defaultData);
            $this->console = Cascade::getLogger('winter_console_logger');
            return;
        }

        $data['loggers']['winter_console_logger'] = [
            'handlers' => ['winter_consoled'],
            'processors' => ['winter_pid_processor']
        ];
        $data['formatters']['winter_console_formatter'] = [
            'class' => WinterConsoleLogFormatter::class,
            'format' => "%datetime% [%extra.process_id%] [%level_name%] - %message%\n"
        ];
        $data['handlers']['winter_consoled'] = [
            'class' => StreamHandler::class,
            'level' => 'INFO',
            'formatter' => 'winter_console_formatter',
            'processors' => ['winter_pid_processor'],
            'stream' => 'php://stdout'
        ];
        $data['processors']['winter_pid_processor'] = [
            'class' => ProcessIdProcessor::class
        ];

        LoggerManager::buildInstance($data);
        $this->console = Cascade::getLogger('winter_console_logger');
    }

    protected function beginModules(): void {
        $appCtx = $this->applicationContext;

        foreach ($appCtx->getModules() as $moduleName) {
            $module = $appCtx->beanByClass($moduleName);

            if ($module instanceof WinterModule) {
                $module->begin($appCtx, $this->appCtxData);
            }
        }
    }

    protected function onApplicationReady(): void {
        $readyEvents = $this->resources->getClassesByAttribute(OnApplicationReady::class);
        /** @var ClassResource[] $resources */
        $resources = [];
        foreach ($readyEvents as $clsRes) {
            /** @var ClassResource $clsRes */
            $resources[$clsRes->getClass()->getName()] = $clsRes;
        }

        foreach ($resources as $resource) {
            /** @var ApplicationReadyEvent $bean */
            $bean = $this->applicationContext->beanByClass($resource->getClass()->getName());
            $bean->onApplicationReady();
        }

        $this->startIdleCheckTimer();
    }

    /**
     * Starts the idle-connection check timer in this process. Server
     * applications override it: their worker and manager processes start
     * the timer, and the master must not create a Swoole event loop before
     * the server starts.
     */
    protected function startIdleCheckTimer(): void {
        /** @var IdleCheckRegistry $idleCheck */
        $idleCheck = $this->applicationContext->beanByClass(IdleCheckRegistry::class);
        $idleCheck->initialize();
    }

    /**
     * Show the application banner with relevant information. The banner can be customized by providing a 
     * banner file in the configuration directory.
     */
    protected function showBanner(): void {
        $bannerFile = $this->propertyCtx->getStr('banner.location', '');

        if ($bannerFile && is_file($bannerFile)) {
            $bannerText = file_get_contents($bannerFile);
        } else {
            $bannerText = <<<EOQ
  _      _______  _______________      ___  ____  ____  ______
 | | /| / /  _/ |/ /_  __/ __/ _ \    / _ )/ __ \/ __ \/_  __/
 | |/ |/ // //    / / / / _// , _/   / _  / /_/ / /_/ / / /   
 |__/|__/___/_/|_/ /_/ /___/_/|_|   /____/\____/\____/ /_/    

\${winterBoot.name}: \${winterBoot.version}
\${app.name}: \${app.version}
\${php.name}: \${php.version}
\${swoole.name}: \${swoole.version}
\${rdkafka.name}: \${rdkafka.version}
\${redis.name}: \${redis.version}
EOQ;
        }

        $appName = $GLOBALS['winter.application.name'] ?? $this->propertyCtx->getStr('winter.application.name', '');
        $appVersion = $GLOBALS['winter.application.version'] ?? $this->propertyCtx->getStr('winter.application.version', '');

        $labels = [
            '${winterBoot.name}' => 'Winter Boot',
            '${winterBoot.version}' => $this->getBootVersion(),
            '${app.name}' => $appName,
            '${app.version}' => $appVersion,
            '${php.name}' => 'PHP',
            '${php.version}' => phpversion() . ', ' . php_sapi_name(),
        ];
        $extensions = ['swoole', 'rdkafka', 'redis'];
        foreach ($extensions as $ext) {
            if (extension_loaded($ext)) {
                $labels['${' . $ext . '.name}'] = ucwords($ext);
                $labels['${' . $ext . '.version}'] = phpversion($ext);
            } else {
                $labels['${' . $ext . '.name}'] = ucwords($ext);
                $labels['${' . $ext . '.version}'] = 'not installed';
            }
        }

        $bannerText = str_replace(array_keys($labels), array_values($labels), $bannerText);
        $bannerText = preg_replace('/[\s:]+$/', '', $bannerText);

        $this->console->info("\n" . $bannerText);
    }

    /**
     * Exit the application with the specified status.
     *
     * @param int $status The exit status.
     * @return void
     */
    public function exit(int $status = 0): void {
        /**
         * Exit after migrations complete.
         *
         * The Swoole IdleCheckRegistry timer event loop is started during datasource building
         * (DataSourceBuilder::buildDataSource calls IdleCheckRegistry::register which calls Timer::tick).
         * This creates a non-blocking event loop that keeps PHP running even after the main logic completes.
         * We need explicit exit() to terminate the process.
         */
        IdleCheckRegistry::clearAll();
        exit($status);
    }

    /**
     * Run the boot application logic. This method should be implemented by subclasses to define the specific 
     * behavior of the boot application.
     */
    protected abstract function runBootApp(): void;

}
