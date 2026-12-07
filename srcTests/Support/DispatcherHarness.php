<?php

declare(strict_types=1);

namespace winterBootTests\Support;

require_once dirname(__DIR__) . '/McpInvokerTest.php';

use dev\winterframework\core\aop\AopInterceptorRegistry;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\web\config\InterceptorRegistry;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\error\DefaultErrorController;
use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\core\web\HandlerInterceptor;
use dev\winterframework\core\web\ResponseRenderer;
use dev\winterframework\io\metrics\prometheus\DefaultPrometheusMetricProvider;
use dev\winterframework\io\metrics\prometheus\NoAdapter;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\io\stream\BufferedHttpOutputStream;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\type\AttributeList;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\InternalHttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use winterBootTests\McpStubRequest;
use winterBootTests\McpTestCtx;
use winterBootTests\McpTestMappings;
use winterBootTests\McpTestProps;

/**
 * A real DispatcherServlet over stub context, routes from scanned
 * controllers, and in-memory output: requests run in-process, no server.
 */
final class DispatcherHarness {

    /** @var array<string, ClassResource> */
    private static array $resources = [];

    public DispatcherServlet $dispatcher;
    public McpTestCtx $appCtx;
    public AopInterceptorRegistry $aopRegistry;
    public InterceptorRegistry $interceptors;

    /**
     * @param string[] $controllers controller classes (instantiated with no arguments)
     * @param array<string, mixed> $props property values
     * @param array<string, list<object>> $aop "Class::method" => AOP attributes to register
     * @param array<string, object> $beans extra beans by class
     */
    public function __construct(
        array $controllers,
        array $props = [],
        array $aop = [],
        ?ErrorController $errorController = null,
        ?HandlerInterceptor $interceptor = null,
        array $beans = [],
        string $metricsAdapter = NoAdapter::class,
        ?\dev\winterframework\core\web\route\RequestMappingRegistry $registry = null
    ) {
        HttpStatus::init();
        $renderer = new DefaultResponseRenderer();
        $error = new DefaultErrorController(new \dev\winterframework\core\web\error\ErrorBodyConfig(
            (bool)($props['winter.web.error.includeCode'] ?? true)));
        (new \ReflectionProperty(DefaultErrorController::class, 'renderer'))->setValue($error, $renderer);

        $byClass = [ResponseRenderer::class => $renderer] + $beans;
        foreach ($controllers as $cls) {
            self::$resources[$cls] ??= ClassResourceScanner::getDefaultScanner()->scanDefaultClass($cls);
            $byClass[$cls] ??= new $cls();
        }
        $this->appCtx = new McpTestCtx($byClass, ['errorController' => $errorController ?? $error]);
        if ($errorController instanceof \dev\winterframework\core\web\error\ProblemDetailErrorController) {
            (new \ReflectionProperty(\dev\winterframework\core\web\error\ProblemDetailErrorController::class, 'appCtx'))
                ->setValue($errorController, $this->appCtx);
        }
        $this->appCtx->byClass[PrometheusMetricRegistry::class] = new PrometheusMetricRegistry(
            $this->appCtx, '', $metricsAdapter, DefaultPrometheusMetricProvider::class
        );

        $ctxData = new ApplicationContextData();
        $ctxData->setPropertyContext(new McpTestProps($props + ['server.context-path' => '']));
        $interceptors = new InterceptorRegistry();
        if ($interceptor !== null) {
            $interceptors->addInterceptor($interceptor, '.*');
        }
        $ctxData->setInterceptorRegistry($interceptors);
        $this->interceptors = $interceptors;
        $this->aopRegistry = new AopInterceptorRegistry($ctxData, $this->appCtx);
        $ctxData->setAopRegistry($this->aopRegistry);

        $mappings = $registry ?? new McpTestMappings();
        foreach ($controllers as $cls) {
            $res = self::$resources[$cls];
            foreach ($res->getMethods() as $m) {
                foreach ($m->getAttributes() as $attr) {
                    if ($attr instanceof RequestMapping) {
                        $mappings->put($attr);
                    }
                }
                $key = $cls . '::' . $m->getMethod()->getShortName();
                if (isset($aop[$key])) {
                    $methRes = new MethodResource();
                    $methRes->setMethod($m->getMethod());
                    $methRes->setAttributes(AttributeList::ofArray($aop[$key]));
                    $this->aopRegistry->register($res, $methRes);
                }
            }
        }
        $this->dispatcher = new DispatcherServlet($mappings, $ctxData, $this->appCtx);
    }

    /** The scanned resource of a controller passed to the constructor. */
    public static function resource(string $class): ClassResource {
        return self::$resources[$class] ??= ClassResourceScanner::getDefaultScanner()->scanDefaultClass($class);
    }

    /** @return array{0: int, 1: mixed, 2: ResponseEntity, 3: string} status, decoded JSON, response, raw body */
    public function call(
        string $method,
        string $uri,
        array $query = [],
        ?array $json = null,
        array $headers = [],
        ?string $rawBody = null,
        ?string $contentType = null
    ): array {
        $h = new HttpHeaders();
        foreach ($headers as $k => $v) {
            $h->add($k, $v);
        }
        $req = new InternalHttpRequest(
            new McpStubRequest(),
            $method,
            $uri,
            $query,
            [],
            $rawBody ?? ($json === null ? '' : json_encode($json)),
            $contentType ?? ($json === null ? '' : 'application/json'),
            $h
        );
        $res = new ResponseEntity();
        $res->setOutputStream(new BufferedHttpOutputStream());
        $this->dispatcher->dispatch($req, $res);
        $raw = $res->getOutputStream()->getContents();
        return [$res->getStatus()->getValue(), json_decode($raw, true), $res, $raw];
    }
}
