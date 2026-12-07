<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\web\error\DefaultErrorController;
use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\core\web\route\RequestMappingRegistry;
use dev\winterframework\core\web\route\VersionedRequestMappingRegistry;
use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\exception\DuplicatePathException;
use dev\winterframework\exception\WinterException;
use dev\winterframework\mcp\McpToolRegistry;
use dev\winterframework\openapi\schema\ValidationSchemaContributor;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\Configuration;
use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\enums\RequestMethod;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\problem\ProblemDetailsConfig;

/**
 * Wires OpenAPI into a web context (2.4+): routes when the context is
 * built, documents once the modules have begun (and for the export
 * command, without any route).
 */
final class OpenApiSupport {
    use Wlf4p;

    private const OTHER_METHODS = [RequestMethod::POST, RequestMethod::PUT, RequestMethod::PATCH, RequestMethod::DELETE];

    /**
     * Registers the controller and its routes when winter.openapi.enabled.
     * No document is built yet.
     *
     * @throws DuplicatePathException WINTER-OPENAPI-0009 when the application already uses a document path
     */
    public static function register(ApplicationContextData $ctxData, RequestMappingRegistry $registry): ?OpenApiController {
        $config = OpenApiConfig::fromProperties($ctxData->getPropertyContext());
        if (!$config->enabled) {
            return null;
        }
        $routes = self::routes($config, self::versioning($registry));
        $controller = new OpenApiController($routes);
        $ctxData->getBeanProvider()->registerInternalBean($controller, OpenApiController::class, false);

        foreach (self::routeMappings($config, $routes) as $mapping) {
            try {
                $registry->put($mapping);
            } catch (DuplicatePathException $e) {
                throw new DuplicatePathException('OpenAPI document path /' . implode(', /', (array)$mapping->path)
                    . ' is already used by the application; set winter.openapi.path', 0, $e)
                    ->withWinterErrorCode(OpenApiError::ROUTE_CLASH);
            }
        }
        return $controller;
    }

    /**
     * The controller's routes: GET serves a document, every other method
     * answers 405.
     * @param array<string, string> $routes from routes()
     * @return RequestMapping[]
     */
    public static function routeMappings(OpenApiConfig $config, array $routes): array {
        // The registry keys mappings by handler method: one handler per route shape.
        $base = ltrim($config->path, '/');
        $get = ['json' => $base . '.json'];
        if ($config->yaml) {
            $get['yaml'] = $base . '.yaml';
        }
        $other = ['notAllowed' => array_values($get)];
        foreach (array_keys($routes) as $path) {
            if (str_starts_with($path, $config->path . '/')) {
                $get['file'] = $base . '/{file}';
                $other['notAllowedFile'] = $base . '/{file}';
                break;
            }
        }
        $refClass = RefKlass::getInstance(OpenApiController::class);
        $out = [];
        foreach ([[$get, [RequestMethod::GET]], [$other, self::OTHER_METHODS]] as [$handlers, $methods]) {
            foreach ($handlers as $handler => $path) {
                $mapping = new RequestMapping(path: $path, method: $methods);
                $mapping->setBeanClass(OpenApiController::class);
                $mapping->init(RefMethod::getInstance($refClass->getMethod($handler)));
                $out[] = $mapping;
            }
        }
        return $out;
    }

    /**
     * Routing path => document name: <path>.json for the first document,
     * <path>/<name>.json for each version document; .yaml alike.
     *
     * @return array<string, string>
     */
    public static function routes(OpenApiConfig $config, ?\dev\winterframework\web\version\ApiVersioning $versioning): array {
        $plan = OpenApiDocumentBuilder::plan($config, $versioning);
        $exts = $config->yaml ? ['json', 'yaml'] : ['json'];
        $routes = [];
        $first = array_key_first($plan);
        foreach ($exts as $ext) {
            $routes[$config->path . '.' . $ext] = $first;
        }
        if (count($plan) > 1 || $first !== 'default') {
            foreach (array_keys($plan) as $name) {
                foreach ($exts as $ext) {
                    $routes[$config->path . '/' . $name . '.' . $ext] = $name;
                }
            }
        }
        return $routes;
    }

    /**
     * Builds every document (any error stops startup).
     * @return array<string, array> document name => document
     */
    public static function buildDocuments(
        ApplicationContextData $ctxData,
        ApplicationContext $appCtx,
        RequestMappingRegistry $registry,
        ?OpenApiConfig $config = null
    ): array {
        $config ??= OpenApiConfig::fromProperties($ctxData->getPropertyContext());
        $builder = self::builder($ctxData, $appCtx, $registry, $config);
        $documents = $builder->buildAll($registry->getAll());
        foreach ($builder->getMessages() as [$level, $message]) {
            $level === 'warning' ? self::logWarning($message) : self::logDebug($message);
        }
        foreach ($documents as $name => $doc) {
            $operations = 0;
            foreach ((array)$doc['paths'] as $item) {
                $operations += count($item);
            }
            self::logInfo('OpenAPI document "' . $name . '" built: ' . $operations . ' operations, '
                . count($doc['components']['schemas'] ?? []) . ' schemas');
        }
        return $documents;
    }

    public static function builder(
        ApplicationContextData $ctxData,
        ApplicationContext $appCtx,
        RequestMappingRegistry $registry,
        OpenApiConfig $config
    ): OpenApiDocumentBuilder {
        $props = $ctxData->getPropertyContext();
        $mcpTools = [];
        if ($appCtx->hasBeanByClass(McpToolRegistry::class)) {
            foreach ($appCtx->beanByClass(McpToolRegistry::class)->all() as $tool) {
                $mcpTools[$tool->className . '::' . $tool->methodName] = $tool->name;
            }
        }
        return new OpenApiDocumentBuilder(
            $config,
            $appCtx->getApplicationName(),
            $appCtx->getApplicationVersion(),
            (string)($props->get('server.context-path', '/') ?? '/'),
            self::errorProvider($ctxData, $appCtx),
            self::beans($ctxData, $appCtx, SecuritySchemeProvider::class),
            self::beans($ctxData, $appCtx, OperationCustomizer::class),
            self::beans($ctxData, $appCtx, OpenApiCustomizer::class),
            [new ValidationSchemaContributor()],
            $props->getBool('winter.web.strictStatusCodes', false),
            self::versioning($registry),
            $mcpTools,
        );
    }

    private static function versioning(RequestMappingRegistry $registry): ?\dev\winterframework\web\version\ApiVersioning {
        return $registry instanceof VersionedRequestMappingRegistry ? $registry->getApiVersioning() : null;
    }

    /**
     * The application's ErrorResponseSchemaProvider bean, else the
     * framework's for its own error controller; null for a custom error
     * controller (its body is unknown: no default error responses).
     */
    private static function errorProvider(ApplicationContextData $ctxData, ApplicationContext $appCtx): ?ErrorResponseSchemaProvider {
        $own = self::beans($ctxData, $appCtx, ErrorResponseSchemaProvider::class);
        if (count($own) > 1) {
            throw new WinterException('More than one ErrorResponseSchemaProvider bean: '
                . implode(', ', array_map(fn($b) => get_class($b), $own)))
                ->withWinterErrorCode(OpenApiError::ERROR_SCHEMA_PROVIDER_AMBIGUOUS);
        }
        if ($own) {
            return $own[0];
        }
        $controller = $appCtx->hasBeanByName('errorController')
            ? $appCtx->beanByName('errorController')
            : ($appCtx->hasBeanByClass(ErrorController::class) ? $appCtx->beanByClass(ErrorController::class) : null);
        if ($controller instanceof ProblemDetailErrorController) {
            return new ProblemDetailErrorResponseSchemaProvider(ProblemDetailsConfig::fromApplicationContext($appCtx));
        }
        if ($controller === null || get_class($controller) === DefaultErrorController::class) {
            return new DefaultErrorResponseSchemaProvider();
        }
        return null;
    }

    /**
     * Beans implementing $interface: scanned #[Component], #[Service] and
     * #[Configuration] classes, sorted by class name.
     *
     * @template T
     * @param class-string<T> $interface
     * @return T[]
     */
    private static function beans(ApplicationContextData $ctxData, ApplicationContext $appCtx, string $interface): array {
        $names = [];
        foreach ($ctxData->getResources() as $class) {
            /** @var ClassResource $class */
            $name = $class->getClass()->getName();
            $isBean = $class->getAttribute(Component::class) !== null
                || $class->getAttribute(Service::class) !== null
                || $class->getAttribute(Configuration::class) !== null;
            if ($isBean && is_a($name, $interface, true)) {
                $names[$name] = true;
            }
        }
        $names = array_keys($names);
        sort($names, SORT_STRING);
        return array_map(fn(string $n) => $appCtx->beanByClass($n), $names);
    }
}
