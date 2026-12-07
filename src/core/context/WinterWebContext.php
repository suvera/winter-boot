<?php

declare(strict_types=1);

namespace dev\winterframework\core\context;

use dev\winterframework\core\web\route\VersionedRequestMappingRegistry;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\actuator\ActuatorController;
use dev\winterframework\actuator\ActuatorEndPoints;
use dev\winterframework\actuator\DefaultActuatorController;
use dev\winterframework\core\web\config\DefaultWebMvcConfigurer;
use dev\winterframework\core\web\config\WebMvcConfigurer;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use dev\winterframework\core\web\route\RequestMappingRegistry;
use dev\winterframework\core\web\route\WinterRequestMappingRegistry;
use dev\winterframework\enums\RequestMethod;
use dev\winterframework\exception\DuplicatePathException;
use dev\winterframework\mcp\exception\McpDefinitionException;
use dev\winterframework\mcp\invoke\DefaultMcpToolInvoker;
use dev\winterframework\mcp\McpController;
use dev\winterframework\mcp\McpServer;
use dev\winterframework\mcp\McpToolExecutor;
use dev\winterframework\mcp\McpToolRegistry;
use dev\winterframework\stereotype\mcp\McpPrompt;
use dev\winterframework\stereotype\mcp\McpResource;
use dev\winterframework\stereotype\mcp\McpTool;
use dev\winterframework\openapi\OpenApiController;
use dev\winterframework\openapi\OpenApiSupport;
use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\util\BeanFinderTrait;
use dev\winterframework\web\HttpRequestDispatcher;
use dev\winterframework\web\session\SessionManager;
use SessionHandlerInterface;

class WinterWebContext implements WebContext {
    use BeanFinderTrait;

    protected RequestMappingRegistry $requestMapping;
    protected DispatcherServlet $dispatcherServlet;
    protected ?OpenApiController $openApi = null;

    public function __construct(
        protected ApplicationContextData $ctxData,
        protected ApplicationContext $appCtx
    ) {
        $this->requestMapping = new WinterRequestMappingRegistry(
            $this->ctxData,
            $this->appCtx
        );

        $this->initDispatcherServlet();

        $this->buildActuator();

        $this->buildSessionDefaults();

        $this->configureWebMvc();

        // After configureWebMvc() (2.4+): MCP service tools leave parameters
        // a HandlerArgumentResolver supplies out of their input schema.
        $this->buildMcp();

        // 2.4+: OpenAPI routes now (a clash fails here); the documents are
        // built by buildOpenApiDocuments() once the modules have begun.
        $this->openApi = OpenApiSupport::register($this->ctxData, $this->requestMapping);

        $this->logValidationSummary();
        $this->logErrorFormat();
        $this->logApiVersioningWarnings();
    }

    /**
     * Boot WARNINGs for API versioning (2.4+): the version header missing
     * from the CORS allowed headers, and app interceptors whose patterns see
     * the raw URI (with the /vN/ segment) under the path strategy.
     */
    private function logApiVersioningWarnings(): void {
        $versioning = $this->requestMapping instanceof VersionedRequestMappingRegistry
            ? $this->requestMapping->getApiVersioning() : null;
        if ($versioning === null) {
            return;
        }
        $warnings = self::apiVersioningWarnings(
            $versioning,
            $this->ctxData->getPropertyContext(),
            $this->ctxData->getInterceptorRegistry()->getInterceptors() !== []
        );
        foreach ($warnings as $warning) {
            self::logWarning($warning);
        }
    }

    /** @return string[] the boot warnings for an API versioning config (pure) */
    public static function apiVersioningWarnings(ApiVersioning $versioning, PropertyContext $props, bool $hasInterceptors): array {
        $out = [];
        if ($versioning->getStrategy() === ApiVersioning::HEADER && !empty($props->get('winter.web.cors.allowedOrigins', []))) {
            $allowed = array_map(fn($h) => strtolower(trim((string)$h)), (array)$props->get('winter.web.cors.allowedHeaders', []));
            if (!in_array('*', $allowed, true) && !in_array(strtolower($versioning->getName()), $allowed, true)) {
                $out[] = 'API versioning header "' . $versioning->getName()
                    . '" is not in winter.web.cors.allowedHeaders: browsers cannot send it cross-origin';
            }
        }
        if ($versioning->getStrategy() === ApiVersioning::PATH && $hasInterceptors) {
            $out[] = 'API path versioning is on: interceptor path patterns match the raw URI including the /vN/ '
                . 'segment; match the request attribute winter.web.routingPath (DispatcherServlet::routingPathOf()) instead';
        }
        return $out;
    }

    /**
     * Boot INFO line for the problem-details error format (2.4+), or a
     * notice that an application errorController bean is used instead.
     */
    protected function logErrorFormat(): void {
        try {
            $config = ProblemDetailsConfig::fromApplicationContext($this->appCtx);
            if (!$config->enabled) {
                return;
            }
            $controller = $this->appCtx->hasBeanByName('errorController')
                ? $this->appCtx->beanByName('errorController')
                : ($this->appCtx->hasBeanByClass(ErrorController::class)
                    ? $this->appCtx->beanByClass(ErrorController::class) : null);
            if ($controller instanceof ProblemDetailErrorController) {
                self::logInfo('Error responses: application/problem+json (typeBaseUri='
                    . ($config->typeBaseUri === '' ? 'about:blank' : $config->typeBaseUri) . ')');
            } else {
                self::logInfo('problemdetails.enabled is true but a custom errorController is registered; '
                    . 'it is used instead');
            }
        } catch (\Throwable $e) {
            self::logDebug('Could not describe the error format: ' . $e::class);
        }
    }

    /**
     * Boot INFO line when any route validates input (2.4+). The metadata
     * itself was built while the routes were (RequestMapping::init()).
     */
    protected function logValidationSummary(): void {
        $dtos = [];
        $params = 0;
        foreach ($this->requestMapping->getAll() as $mapping) {
            if (!$mapping instanceof RequestMapping) {
                continue;
            }
            foreach ([...$mapping->getBuiltinConstraints(), ...$mapping->getCustomConstraints()] as $meta) {
                if ($meta->isBody) {
                    $body = $mapping->getRequestBody();
                    if ($body !== null && $body->getVariableType() !== 'string') {
                        $dtos[$body->getVariableType()] = true;
                    }
                } else {
                    $params++;
                }
            }
        }
        if ($dtos !== [] || $params > 0) {
            self::logInfo('Validation: ' . count($dtos) . ' request DTO class(es), '
                . $params . ' constrained route parameter(s)');
        }
    }

    protected function initDispatcherServlet() {
        $this->dispatcherServlet = new DispatcherServlet(
            $this->requestMapping,
            $this->ctxData,
            $this->appCtx
        );
    }

    /** 2.4+: the routes, for tools that read them (headless boots). */
    /**
     * Builds the OpenAPI documents (2.4+, when winter.openapi.enabled):
     * after module begin(), before serving; in the Swoole master, so
     * workers inherit them. Any error stops startup. Idempotent.
     */
    public function buildOpenApiDocuments(): void {
        if ($this->openApi === null || $this->openApi->isReady()) {
            return;
        }
        $this->openApi->setDocuments(OpenApiSupport::buildDocuments($this->ctxData, $this->appCtx, $this->requestMapping));
    }

    public function getRequestMappingRegistry(): RequestMappingRegistry {
        return $this->requestMapping;
    }

    public function getDispatcher(): HttpRequestDispatcher {
        return $this->dispatcherServlet;
    }

    protected function buildActuator(): void {
        $propCtx = $this->ctxData->getPropertyContext();
        if (!$propCtx->getBool('management.endpoints.enabled', false)) {
            return;
        }

        $controller = new DefaultActuatorController(
            $this->ctxData,
            $this->appCtx,
            $this->requestMapping,
            $this->dispatcherServlet
        );

        $this->ctxData->getBeanProvider()->registerInternalBean(
            $controller,
            ActuatorController::class,
            false
        );
        $refClass = RefKlass::getInstance(DefaultActuatorController::class);
        $endPoints = ActuatorEndPoints::getEndPoints();

        foreach ($endPoints as $name => $def) {
            $enabledFlag = $name . '.enabled';
            if (!$propCtx->getBool($enabledFlag, false)) {
                continue;
            }

            $path = $propCtx->get($name . '.path', $def['path']);

            $mapping = $this->requestMapping->find($path, RequestMethod::GET);
            if ($mapping != null) {
                throw new DuplicatePathException(
                    "Actuator Duplicate Path '$path' "
                        . 'detected at '
                        . ReflectionUtil::getFqName($mapping->getMapping()->getRefOwner())
                );
            }

            $mapping = new RequestMapping(
                path: $path,
                method: [RequestMethod::GET]
            );
            $mapping->setBeanClass(ActuatorController::class);
            $mapping->init(RefMethod::getInstance($refClass->getMethod($def['handler'])));

            $this->requestMapping->put($mapping);
        }
    }

    /**
     * Serves the application's #[McpTool], #[McpResource] and #[McpPrompt]
     * methods on POST <context-path><winter.mcp.path> (default /mcp).
     * Nothing is registered, and nothing runs, when the application has none.
     * Tool definitions are derived here, so a broken tool fails at boot.
     */
    protected function buildMcp(): void {
        $resources = $this->ctxData->getResources();
        if (!$resources->hasAttribute(McpTool::class)
            && !$resources->hasAttribute(McpResource::class)
            && !$resources->hasAttribute(McpPrompt::class)) {
            return;
        }
        $registry = McpToolRegistry::fromResources(
            $resources,
            $this->ctxData->getInterceptorRegistry()->getArgumentResolvers()
        );
        if ($registry->isEmpty()) {
            return;
        }

        $propCtx = $this->ctxData->getPropertyContext();
        $path = '/' . trim((string)$propCtx->get('winter.mcp.path', McpController::DEFAULT_PATH), '/');
        if ($path === '/') {
            throw new McpDefinitionException('winter.mcp.path must not be empty');
        }
        $contextPath = (string)($propCtx->get('server.context-path', '/') ?? '/');
        $allowedOrigins = $propCtx->get('winter.mcp.allowedOrigins', []);
        if (!is_array($allowedOrigins)) {
            $allowedOrigins = [(string)$allowedOrigins];
        }

        $serverInfo = [
            'name' => (string)$propCtx->get('winter.mcp.serverName', $this->appCtx->getApplicationName()),
            'version' => $this->appCtx->getApplicationVersion(),
        ];
        $title = (string)$propCtx->get('winter.mcp.serverTitle', '');
        if ($title !== '') {
            $serverInfo['title'] = $title;
        }

        $server = new McpServer(
            $registry,
            new DefaultMcpToolInvoker($this->appCtx, $this->dispatcherServlet, $contextPath,
                $this->ctxData->getInterceptorRegistry()),
            $serverInfo,
            (string)$propCtx->get('winter.mcp.instructions', ''),
            $this->appCtx,
        );
        $controller = new McpController(
            $server,
            array_values(array_filter($allowedOrigins, 'is_string')),
            (int)$propCtx->get('winter.mcp.maxBodyBytes', McpController::DEFAULT_MAX_BODY_BYTES),
        );

        $this->ctxData->getBeanProvider()->registerInternalBean(
            $controller,
            McpController::class,
            false
        );
        $this->ctxData->getBeanProvider()->registerInternalBean(
            $registry,
            McpToolRegistry::class,
            false
        );
        // 2.4+: the AI tool loop runs #[McpTool] methods through the same pipeline as /mcp.
        $this->ctxData->getBeanProvider()->registerInternalBean(
            $server->executor(),
            McpToolExecutor::class,
            false
        );

        $refClass = RefKlass::getInstance(McpController::class);
        foreach (['post' => [RequestMethod::POST], 'notAllowed' => [RequestMethod::GET, RequestMethod::DELETE]]
                 as $handler => $methods) {
            $mapping = new RequestMapping(path: $path, method: $methods);
            $mapping->setBeanClass(McpController::class);
            $mapping->init(RefMethod::getInstance($refClass->getMethod($handler)));
            // put() throws DuplicatePathException when the app already uses the path.
            $this->requestMapping->put($mapping);
        }
    }

    /**
     * Registers session defaults so no per-project SessionConfig is
     * needed for the common case. Every bean is registered with
     * overwrite disabled: an application bean of the same class (or, for
     * the store, the same SessionHandlerInterface return type) silently
     * wins, following the same pattern as the actuator above.
     *
     * Defaults: a stateless SessionManager and PHP's file-based
     * SessionHandler as the store. SessionOptions is deliberately NOT
     * a bean: each login flow constructs its own (admin and user
     * sessions need different cookies), so there is no single
     * configuration to share. Redis
     * (dev\winterframework\data\redis\session\RedisSessionStore in
     * winter-data-redis) and PDBC stores are opt-in via the
     * application's own beans.
     */
    protected function buildSessionDefaults(): void {
        $provider = $this->ctxData->getBeanProvider();

        $provider->registerInternalBean(
            new SessionManager(),
            SessionManager::class,
            false
        );

        $provider->registerInternalBean(
            new \SessionHandler(),
            SessionHandlerInterface::class,
            false
        );
    }

    protected function configureWebMvc(): void {
        /** @var WebMvcConfigurer $webConfig */
        $webConfig = $this->findBean(
            $this->appCtx,
            'webMvcConfigurer',
            WebMvcConfigurer::class,
            DefaultWebMvcConfigurer::class
        );
        $webConfig->addInterceptors($this->ctxData->getInterceptorRegistry());
    }
}
