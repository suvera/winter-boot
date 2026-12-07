<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\core\web\route\WinterRequestMappingRegistry;
use dev\winterframework\enums\RequestMethod;
use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\mcp\McpToolDefinitionFactory;
use dev\winterframework\openapi\schema\OpenApiSchemaDeriver;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\schema\PhpDocTypeParser;
use dev\winterframework\schema\SchemaDeriver;
use dev\winterframework\schema\SchemaException;
use dev\winterframework\schema\SchemaMode;
use dev\winterframework\stereotype\openapi\ApiResponse;
use dev\winterframework\stereotype\openapi\Operation;
use dev\winterframework\stereotype\openapi\Param;
use dev\winterframework\stereotype\openapi\SecurityRequirement;
use dev\winterframework\stereotype\openapi\Tag;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\web\http\HttpUploadedFile;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\http\StreamingResponseEntity;
use dev\winterframework\web\version\ApiVersion;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\view\View;
use JsonSerializable;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use SplFileInfo;

/**
 * Builds OpenAPI 3.1 documents from route mappings. Pure: no container,
 * no I/O beyond reading source files for PHPDoc imports, so tests build
 * documents from hand-made mappings.
 *
 * Output is deterministic: paths sorted by template then method,
 * components and tags sorted by name.
 */
final class OpenApiDocumentBuilder {

    public const OPENAPI_VERSION = '3.1.0';

    /** Methods an all-methods mapping is documented with. */
    private const ALL_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** Order of methods inside a path item. */
    private const METHOD_ORDER = ['GET', 'PUT', 'POST', 'DELETE', 'OPTIONS', 'HEAD', 'PATCH', 'TRACE'];

    private const PARSER_MEDIA_TYPES = [
        'application/json', 'application/x-www-form-urlencoded', 'multipart/form-data', 'application/xml',
    ];

    /** Header/parameter names whose default value is never documented. */
    private const SECRET_NAME = '/(authorization|cookie|token|secret|password|passwd|api[-_]?key|credential)/i';

    private const OPERATION_ID_REGEX = '/^[A-Za-z_][A-Za-z0-9_.\-]{0,127}$/D';

    /** Placeholder ref prefixes, one per schema mode, resolved when the document is assembled. */
    private const MODE_PREFIX = '#winter-mode/';

    /** @var string[] boot messages: [level, text] */
    private array $messages = [];

    /** @var array<string, string> explicit #[Schema(name:)] => class, for the current document */
    private array $explicitNames = [];

    /** @var array<string, OpenApiSchemaDeriver> per mode name, for the current document */
    private array $derivers = [];

    /** @var array<string, array> tag name => description, for the current document */
    private array $tags = [];

    /**
     * @param SecuritySchemeProvider[] $schemeProviders
     * @param OperationCustomizer[] $operationCustomizers
     * @param OpenApiCustomizer[] $documentCustomizers
     * @param \dev\winterframework\schema\SchemaConstraintContributor[] $contributors
     * @param array<string, string> $mcpTools "Class::method" => MCP tool name
     */
    public function __construct(
        private readonly OpenApiConfig $config,
        private readonly string $appName = '',
        private readonly string $appVersion = '',
        private readonly string $contextPath = '/',
        private readonly ?ErrorResponseSchemaProvider $errorProvider = null,
        private readonly array $schemeProviders = [],
        private readonly array $operationCustomizers = [],
        private readonly array $documentCustomizers = [],
        private readonly array $contributors = [],
        private readonly bool $strictStatusCodes = false,
        private readonly ?ApiVersioning $versioning = null,
        private readonly array $mcpTools = [],
    ) {
    }

    /** @return array<int, array{0: string, 1: string}> [level (debug|warning), message] collected while building */
    public function getMessages(): array {
        return $this->messages;
    }

    /**
     * Every document: "default" without API versioning (or with
     * versionDocuments off), else one "v<version>" per supported version.
     *
     * @param RequestMapping[] $mappings
     * @return array<string, array> document name => document; the first is the one served at <path>.json
     */
    public function buildAll(array $mappings): array {
        $out = [];
        foreach (self::plan($this->config, $this->versioning) as $name => $version) {
            $out[$name] = $this->build($mappings, $name, $version);
        }
        return $out;
    }

    /**
     * The documents to build, by name: "default", or with API versioning
     * (and versionDocuments) "v<version>" per supported version, the
     * default version (else the highest) first.
     *
     * @return array<string, ?ApiVersion>
     */
    public static function plan(OpenApiConfig $config, ?ApiVersioning $versioning): array {
        if ($versioning === null || !$config->versionDocuments || $versioning->getSupportedVersions() === []) {
            return ['default' => null];
        }
        $supported = $versioning->getSupportedVersions();
        $main = $versioning->getDefaultVersion() ?? $supported[count($supported) - 1];
        $out = ['v' . self::shortVersion($main) => $main];
        foreach ($supported as $v) {
            $out['v' . self::shortVersion($v)] ??= $v;
        }
        return $out;
    }

    /** "2" for 2.0.0, "1.1" for 1.1.0, "1.2.3" as is. */
    public static function shortVersion(ApiVersion $v): string {
        $s = (string)$v;
        while (str_ends_with($s, '.0') && substr_count($s, '.') > 0) {
            $s = substr($s, 0, -2);
        }
        return $s;
    }

    /**
     * One document.
     * @param RequestMapping[] $mappings
     */
    public function build(array $mappings, string $name, ?ApiVersion $version): array {
        $this->explicitNames = [];
        $this->derivers = [];
        $this->tags = [];

        $entries = $this->select($this->entries($mappings), $version);

        $paths = [];
        $owners = [];
        $ids = new OperationIdAllocator($this->config->operationIdStyle);
        foreach ($entries as $e) {
            $ids->reserve($e);
        }
        foreach ($entries as $e) {
            $key = $e['path'] . ' ' . $e['httpMethod'];
            if (isset($owners[$key])) {
                throw new WinterException('OpenAPI document "' . $name . '": ' . $owners[$key] . ' and '
                    . $e['id'] . ' are both documented as ' . $key)
                    ->withWinterErrorCode(OpenApiError::DOCUMENT_PATH_COLLISION);
            }
            $owners[$key] = $e['id'];
            $paths[$e['path']][strtolower($e['httpMethod'])] = $this->operation($e, $ids->idFor($e), $version);
        }
        ksort($paths, SORT_STRING);
        foreach ($paths as &$item) {
            uksort($item, fn($a, $b) => array_search(strtoupper($a), self::METHOD_ORDER, true)
                <=> array_search(strtoupper($b), self::METHOD_ORDER, true));
        }
        unset($item);

        $doc = [
            'openapi' => self::OPENAPI_VERSION,
            'info' => $this->info($version),
        ];
        $servers = $this->servers();
        if ($servers) {
            $doc['servers'] = $servers;
        }
        if ($this->tags) {
            ksort($this->tags, SORT_STRING);
            $doc['tags'] = [];
            foreach ($this->tags as $tag => $description) {
                $doc['tags'][] = $description === '' ? ['name' => $tag] : ['name' => $tag, 'description' => $description];
            }
        }
        $doc['paths'] = $paths ?: new \stdClass();
        $components = $this->components($paths);
        if ($components) {
            $doc['components'] = $components;
        }
        $doc = $this->resolveModeRefs($doc);

        // Customizers see the finished operation: component refs resolved.
        foreach ($entries as $e) {
            $method = strtolower($e['httpMethod']);
            foreach ($this->operationCustomizers as $customizer) {
                $doc['paths'][$e['path']][$method] = $customizer->customize($doc['paths'][$e['path']][$method],
                    new OperationContext($e['mapping'], $e['method'], $e['httpMethod'], $e['path'], $name));
            }
        }

        foreach ($this->documentCustomizers as $customizer) {
            $doc = $customizer->customize($doc, $name);
        }
        return $doc;
    }

    // ------------------------------------------------------------ selection

    /**
     * @param RequestMapping[] $mappings
     * @return array<int, array> one entry per mapping x path x HTTP method, sorted
     */
    private function entries(array $mappings): array {
        $out = [];
        foreach ($mappings as $mapping) {
            $beanClass = $mapping->getBeanClass();
            if ($beanClass === OpenApiController::class || ($beanClass !== '' && !$this->config->includeInternal)) {
                continue;
            }
            $owner = $mapping->getRefOwner();
            if (!$owner instanceof RefMethod) {
                continue;
            }
            $method = new ReflectionMethod($owner->getDeclaringClass()->getName(), $owner->getShortName());
            $op = self::attr($method, Operation::class);
            if ($op?->hidden) {
                continue;
            }
            // An empty method list was expanded to every method by init().
            $all = $mapping->method === [] || count($mapping->method) >= count(RequestMethod::getAll());
            $methods = $all ? self::ALL_METHODS : array_map('strtoupper', array_values($mapping->method));
            if ($all) {
                $this->messages[] = ['debug', 'OpenAPI: ' . $mapping->getId() . ' accepts every method; documented as '
                    . implode(', ', self::ALL_METHODS)];
            }
            foreach (array_keys($mapping->getUriPaths()) as $template) {
                $template = trim((string)$template, '/');
                if ($this->config->isExcluded($template)) {
                    continue;
                }
                foreach ($methods as $httpMethod) {
                    $out[] = [
                        'mapping' => $mapping,
                        'method' => $method,
                        'id' => $mapping->getId(),
                        'template' => $template,
                        'path' => '/' . $template,
                        'httpMethod' => $httpMethod,
                        'requirement' => $mapping->getApiVersion(),
                    ];
                }
            }
        }
        usort($out, fn($a, $b) => [$a['template'], self::methodRank($a['httpMethod']), $a['id']]
            <=> [$b['template'], self::methodRank($b['httpMethod']), $b['id']]);
        return $out;
    }

    private static function methodRank(string $m): int {
        $i = array_search($m, self::METHOD_ORDER, true);
        return $i === false ? 99 : $i;
    }

    /**
     * The entries a version document holds (doc 10's selection, through
     * the registry's own helper), with path-strategy paths rewritten.
     */
    private function select(array $entries, ?ApiVersion $version): array {
        if ($version === null) {
            return $entries;
        }
        $pathStrategy = $this->versioning->getStrategy() === ApiVersioning::PATH;
        $groups = [];
        foreach ($entries as $i => $e) {
            $groups[$e['template'] . ' ' . $e['httpMethod']][$i] = $e;
        }
        $keep = [];
        foreach ($groups as $group) {
            $requirements = [];
            $byKey = [];
            foreach ($group as $i => $e) {
                $key = $e['requirement']?->key() ?? '*';
                $byKey[$key] = $i;
                $requirements[$key] = $e['requirement'];
            }
            if ($pathStrategy) {
                if (isset($byKey['*'])) {
                    $keep[$byKey['*']] = true;
                }
                $versioned = array_filter($requirements, fn($r) => $r !== null);
                $chosen = WinterRequestMappingRegistry::selectVariant($versioned, $version, true);
            } else {
                $chosen = WinterRequestMappingRegistry::selectVariant($requirements, $version);
            }
            if ($chosen !== null) {
                $keep[$byKey[$chosen]] = true;
            }
        }
        $out = [];
        foreach ($entries as $i => $e) {
            if (!isset($keep[$i])) {
                continue;
            }
            if ($pathStrategy && $e['requirement'] !== null) {
                $parts = $e['template'] === '' ? [] : explode('/', $e['template']);
                array_splice($parts, min($this->versioning->getIndex(), count($parts)), 0, ['v' . self::shortVersion($version)]);
                $e['path'] = '/' . implode('/', $parts);
            }
            $out[] = $e;
        }
        usort($out, fn($a, $b) => [$a['path'], self::methodRank($a['httpMethod']), $a['id']]
            <=> [$b['path'], self::methodRank($b['httpMethod']), $b['id']]);
        return $out;
    }

    // ------------------------------------------------------------ operations

    private function operation(array $e, string $operationId, ?ApiVersion $version): array {
        /** @var RequestMapping $mapping */
        $mapping = $e['mapping'];
        /** @var ReflectionMethod $method */
        $method = $e['method'];
        $class = $method->getDeclaringClass();
        $op = self::attr($method, Operation::class);
        $doc = $method->getDocComment();
        $where = $class->getName() . '::' . $method->getName() . '()';

        $operation = [];
        $tags = $this->tagsOf($method, $op);
        if ($tags) {
            $operation['tags'] = $tags;
        }
        $summary = $op?->summary ?: PhpDocTypeParser::summary($doc);
        if ($summary !== '') {
            $operation['summary'] = $summary;
        }
        $description = $op?->description ?: self::docDescription($doc);
        if ($description !== '') {
            $operation['description'] = $description;
        }
        $operation['operationId'] = $operationId;

        $docParams = PhpDocTypeParser::params($doc);
        [$parameters, $body] = $this->parameters($e, $mapping, $method, $docParams, $version);
        if ($parameters) {
            $operation['parameters'] = $parameters;
        }
        if ($body !== null) {
            $operation['requestBody'] = $body;
        }
        $operation['responses'] = $this->responses($e, $method, $where, $parameters !== [] || $body !== null, $version);

        $deprecation = ($version !== null && $e['requirement'] !== null) ? $this->versioning->getDeprecation($version) : null;
        if (($op?->deprecated ?? false) || $method->getAttributes('Deprecated') !== [] || $deprecation !== null) {
            $operation['deprecated'] = true;
        }
        $security = $this->security($method);
        if ($security !== null) {
            $operation['security'] = $security;
        }
        $tool = $this->mcpTools[$class->getName() . '::' . $method->getName()] ?? null;
        if ($tool !== null) {
            $operation['x-mcp-tool'] = $tool;
        }
        return $operation;
    }

    private function tagsOf(ReflectionMethod $method, ?Operation $op): array {
        if ($op !== null && $op->tags !== []) {
            foreach ($op->tags as $t) {
                $this->tags[(string)$t] ??= '';
            }
            return array_values(array_map('strval', $op->tags));
        }
        $tag = self::attr($method, Tag::class) ?? self::classAttr($method->getDeclaringClass(), Tag::class);
        if ($tag !== null) {
            if ($tag->description !== '' || !isset($this->tags[$tag->name])) {
                $this->tags[$tag->name] = $tag->description !== '' ? $tag->description : ($this->tags[$tag->name] ?? '');
            }
            return [$tag->name];
        }
        $name = (string)preg_replace('/Controller$/', '', $method->getDeclaringClass()->getShortName());
        $name = $name === '' ? $method->getDeclaringClass()->getShortName() : $name;
        $this->tags[$name] ??= '';
        return [$name];
    }

    /** @return array{0: array, 1: ?array} parameters, requestBody */
    private function parameters(array $e, RequestMapping $mapping, ReflectionMethod $method, array $docParams, ?ApiVersion $version): array {
        $class = $method->getDeclaringClass();
        $input = $this->deriver(SchemaMode::INPUT);
        $pathVars = [];
        foreach ($mapping->getAllowedPathVariables() as $uriName => $pv) {
            /** @var PathVariable $pv */
            $pathVars[$pv->getVariableName()] = [(string)$uriName, $pv];
        }
        $requestParams = [];
        foreach ($mapping->getRequestParams() as $rp) {
            /** @var RequestParam $rp */
            $requestParams[$rp->getVariableName()] = $rp;
        }
        $requestBody = $mapping->getRequestBody();

        $params = [];
        $form = [];
        $formRequired = [];
        $body = null;
        foreach ($method->getParameters() as $param) {
            $php = $param->getName();
            $label = $class->getName() . '::' . $method->getName() . '() parameter $' . $php;
            $paramAttr = self::paramAttr($param);
            $description = $paramAttr?->description ?: ($docParams[$php]['description'] ?? '');
            $sensitive = $param->getAttributes(\SensitiveParameter::class) !== [];

            if (isset($pathVars[$php])) {
                [$uriName, $pv] = $pathVars[$php];
                $schema = match ($pv->getVariableType()) {
                    'int' => ['type' => 'integer', 'minimum' => 0],
                    'float' => ['type' => 'number', 'minimum' => 0],
                    'bool' => ['type' => 'boolean'],
                    default => ['type' => 'string', 'pattern' => '^[a-zA-Z_0-9\-\.\:\;\$\=\+\&\%]+$'],
                };
                $schema = $this->contribute($input, $param, $schema);
                $params[] = $this->parameter($uriName, 'path', true, $schema, $description, $paramAttr, $sensitive);
                continue;
            }

            if (isset($requestParams[$php])) {
                $rp = $requestParams[$php];
                $source = $rp->getSource();
                if ($source === 'header' && $rp->getVariableType()->isArrayType()) {
                    $schema = ['type' => 'array', 'items' => ['type' => 'string']];
                } else {
                    $schema = $this->safeSchema($input, $param, null, $label);
                }
                $schema = $this->contribute($input, $param, $schema);
                $forced = !empty($schema[SchemaDeriver::REQUIRED_MARKER]);
                unset($schema[SchemaDeriver::REQUIRED_MARKER]);
                $mayShowDefault = !$sensitive && preg_match(self::SECRET_NAME, $rp->name) !== 1;
                if ($mayShowDefault && $rp->defaultValue !== null && SchemaDeriver::isJsonValue($rp->defaultValue)) {
                    $schema['default'] = SchemaDeriver::jsonDefault($rp->defaultValue, $schema);
                }
                $required = $rp->required || $forced;
                if ($source === 'post') {
                    $form[$rp->name] = SchemaDeriver::jsonNode($description === '' ? $schema : SchemaDeriver::describe($schema, $description));
                    if ($required) {
                        $formRequired[] = $rp->name;
                    }
                    continue;
                }
                $in = match ($source) {
                    'header' => 'header',
                    'cookie' => 'cookie',
                    default => 'query',
                };
                if ($source === 'request') {
                    $description = trim($description . ' (also accepted as a form field)');
                }
                $p = $this->parameter($rp->name, $in, $required, $schema, $description, $paramAttr, $sensitive);
                if ($in === 'header' && ($schema['type'] ?? null) === 'array') {
                    $p['style'] = 'simple';
                }
                $params[] = $p;
                continue;
            }

            if ($requestBody !== null && $requestBody->getVariableName() === $php) {
                $body = $this->requestBody($mapping, $param, $requestBody->getVariableType(), $requestBody->required,
                    $docParams[$php]['type'] ?? null, $description, $label);
            }
            // HttpRequest / ResponseEntity and resolver-supplied parameters are not documented.
        }

        if ($body === null && $form !== []) {
            ksort($form, SORT_STRING);
            $schema = ['type' => 'object', 'properties' => $form];
            if ($formRequired) {
                $schema['required'] = $formRequired;
            }
            $body = ['required' => $formRequired !== [], 'content' => ['application/x-www-form-urlencoded' => ['schema' => $schema]]];
        }

        // The version, for versioned operations under the header and query strategies.
        if ($version !== null && $e['requirement'] !== null && $this->versioning->getStrategy() !== ApiVersioning::PATH) {
            $default = $this->versioning->getDefaultVersion();
            $params[] = [
                'name' => $this->versioning->getName(),
                'in' => $this->versioning->getStrategy() === ApiVersioning::HEADER ? 'header' : 'query',
                'required' => !($default !== null && $default->equals($version)),
                'schema' => ['type' => 'string', 'enum' => [self::shortVersion($version)]],
            ];
        }
        return [$params, $body];
    }

    private function parameter(string $name, string $in, bool $required, array $schema, string $description, ?Param $attr, bool $sensitive): array {
        $required = $required || !empty($schema[SchemaDeriver::REQUIRED_MARKER]);
        unset($schema[SchemaDeriver::REQUIRED_MARKER]);
        if ($sensitive) {
            unset($schema['default']);
            if (($schema['type'] ?? null) === 'string') {
                $schema['format'] = 'password';
            }
        }
        $p = ['name' => $name, 'in' => $in];
        if ($description !== '') {
            $p['description'] = $description;
        }
        $p['required'] = $in === 'path' ? true : $required;
        if ($attr?->deprecated) {
            $p['deprecated'] = true;
        }
        $p['schema'] = SchemaDeriver::jsonNode($schema);
        if ($attr !== null && $attr->example !== null && !$sensitive) {
            $p['example'] = $attr->example;
        }
        return $p;
    }

    private function contribute(OpenApiSchemaDeriver $d, ReflectionParameter $param, array $schema): array {
        return $d->applyContributors($param, $schema);
    }

    private function safeSchema(OpenApiSchemaDeriver $d, ReflectionParameter $param, ?string $docType, string $label): array {
        try {
            return $d->valueSchema($param->getType(), $docType, $param->getDeclaringClass(), $label);
        } catch (SchemaException $ex) {
            $this->messages[] = ['debug', 'OpenAPI: no schema for ' . $label . ': ' . $ex->getMessage()];
            return [];
        }
    }

    private function requestBody(RequestMapping $mapping, ReflectionParameter $param, string $type, bool $required,
                                 ?string $docType, string $description, string $label): array {
        $consumes = array_values(array_map('strval', $mapping->consumes ?? []));
        if ($type === 'string') {
            $schema = ['type' => 'string'];
            $media = $consumes ?: ['text/plain'];
        } else {
            $schema = $this->contribute($this->deriver(SchemaMode::INPUT), $param,
                $this->safeSchema($this->deriver(SchemaMode::INPUT), $param, $docType, $label));
            unset($schema[SchemaDeriver::REQUIRED_MARKER]);
            $media = $consumes ?: self::PARSER_MEDIA_TYPES;
        }
        $content = [];
        foreach ($media as $m) {
            $content[$m] = ['schema' => SchemaDeriver::jsonNode($schema)];
        }
        $body = [];
        if ($description !== '') {
            $body['description'] = $description;
        }
        $body['required'] = $required;
        $body['content'] = $content;
        return $body;
    }

    // ------------------------------------------------------------ responses

    private function responses(array $e, ReflectionMethod $method, string $where, bool $hasInput, ?ApiVersion $version): array {
        $responses = [];
        $explicit = [];
        foreach ($method->getAttributes(ApiResponse::class) as $attr) {
            /** @var ApiResponse $r */
            $r = $attr->newInstance();
            $status = self::statusKey($r->status, $where);
            if (isset($explicit[$status])) {
                throw new WinterException($where . ': #[ApiResponse] status ' . $status . ' is declared twice')
                    ->withWinterErrorCode(OpenApiError::API_RESPONSE_INVALID);
            }
            $explicit[$status] = $this->explicitResponse($r, $method, $where);
        }

        if (!isset($explicit['200']) && !self::hasSuccess($explicit)) {
            $responses['200'] = $this->derivedSuccess($method, $where);
        }
        foreach ($explicit as $status => $response) {
            $responses[$status] = $response;
        }

        if ($this->config->defaultErrorResponses && $this->errorProvider !== null) {
            $defaults = [];
            if ($hasInput) {
                $defaults['400'] = 'BadRequest';
            }
            if ($e['mapping']->getAllowedPathVariables() !== []) {
                $defaults['404'] = 'NotFound';
            }
            if ($this->strictStatusCodes && !empty($e['mapping']->consumes)) {
                $defaults['415'] = 'UnsupportedMediaType';
            }
            $defaults['500'] = 'InternalError';
            foreach ($defaults as $status => $component) {
                $responses[$status] ??= ['$ref' => '#/components/responses/' . $component];
            }
        }

        $deprecation = ($version !== null && $e['requirement'] !== null) ? $this->versioning->getDeprecation($version) : null;
        if ($deprecation !== null) {
            $headers = [];
            foreach (array_keys($deprecation->headers()) as $h) {
                $headers[$h] = ['description' => 'API version ' . self::shortVersion($version) . ' deprecation',
                    'schema' => ['type' => 'string']];
            }
            foreach ($responses as $status => &$response) {
                if (str_starts_with((string)$status, '2') && !isset($response['$ref']) && $headers) {
                    $response['headers'] = ($response['headers'] ?? []) + $headers;
                }
            }
            unset($response);
        }

        uksort($responses, fn($a, $b) => self::statusRank((string)$a) <=> self::statusRank((string)$b));
        return $responses;
    }

    private static function hasSuccess(array $explicit): bool {
        foreach (array_keys($explicit) as $s) {
            if (str_starts_with((string)$s, '2')) {
                return true;
            }
        }
        return false;
    }

    private static function statusRank(string $s): string {
        return $s === 'default' ? '9' : str_pad($s, 3, '0');
    }

    private static function statusKey(int|string $status, string $where): string {
        $s = strtoupper((string)$status);
        if ($s === 'DEFAULT') {
            return 'default';
        }
        if (preg_match('/^[1-5](\d\d|XX)$/D', $s) !== 1) {
            throw new WinterException($where . ': #[ApiResponse] status must be 100-599, "1XX".."5XX" or "default"')
                ->withWinterErrorCode(OpenApiError::API_RESPONSE_INVALID);
        }
        return $s;
    }

    private function explicitResponse(ApiResponse $r, ReflectionMethod $method, string $where): array {
        $response = ['description' => $r->description !== '' ? $r->description : self::reason((string)$r->status)];
        if ($r->headers) {
            $headers = [];
            foreach ($r->headers as $h => $desc) {
                $headers[(string)$h] = ['description' => (string)$desc, 'schema' => ['type' => 'string']];
            }
            ksort($headers, SORT_STRING);
            $response['headers'] = $headers;
        }
        $schema = null;
        if ($r->schema !== null) {
            $schema = $r->schema;
        } elseif ($r->type !== null && $r->type !== '') {
            $mode = $r->jsonNames ? SchemaMode::OUTPUT : SchemaMode::TYPED_BODY;
            $node = PhpDocTypeParser::parse($r->type, $method->getDeclaringClass());
            if (PhpDocTypeParser::hasUntyped($node)) {
                throw new WinterException($where . ': #[ApiResponse] type "' . $r->type . '" is not understood')
                    ->withWinterErrorCode(OpenApiError::API_RESPONSE_INVALID);
            }
            try {
                $schema = $this->deriver($mode)->nodeSchema($node, $where . ' #[ApiResponse(' . $r->status . ')]');
            } catch (SchemaException $ex) {
                throw new WinterException($ex->getMessage(), 0, $ex)->withWinterErrorCode(OpenApiError::API_RESPONSE_INVALID);
            }
        }
        if ($schema !== null) {
            if ($r->mediaType === 'text/event-stream') {
                $response['content'] = [$r->mediaType => ['schema' => ['type' => 'string'], 'x-itemSchema' => SchemaDeriver::jsonNode($schema)]];
            } else {
                $response['content'] = [$r->mediaType => ['schema' => SchemaDeriver::jsonNode($schema)]];
            }
        } elseif ($r->mediaType !== 'application/json') {
            $response['content'] = [$r->mediaType => ['schema' => ['type' => 'string']]];
        }
        return $response;
    }

    private function derivedSuccess(ReflectionMethod $method, string $where): array {
        $type = $method->getReturnType();
        $name = $type instanceof ReflectionNamedType ? $type->getName() : null;
        $ok = ['description' => 'OK'];
        if ($name === null) {
            return $ok + ['content' => ['application/json' => ['schema' => new \stdClass()]]];
        }
        $lower = strtolower($name);
        if (in_array($lower, ['void', 'never', 'null'], true)) {
            return $ok;
        }
        if (in_array($lower, ['string', 'int', 'float', 'bool', 'true', 'false'], true)) {
            return $ok + ['content' => ['text/plain' => ['schema' => ['type' => 'string']]]];
        }
        if ($lower === 'array' || $lower === 'iterable' || $lower === 'mixed') {
            $returnTag = PhpDocTypeParser::returnTag($method->getDocComment());
            if ($returnTag !== null && ($returnTag['description'] ?? '') !== '') {
                $ok['description'] = $returnTag['description'];
            }
            $schema = [];
            if ($returnTag === null) {
                $this->messages[] = ['debug', 'OpenAPI: no response schema for ' . $where
                    . ': describe it with @return or #[ApiResponse]'];
            } else {
                try {
                    $schema = $this->deriver(SchemaMode::REST_BODY)->valueSchema(null, $returnTag['type'], $method->getDeclaringClass(), $where);
                } catch (SchemaException $ex) {
                    $this->messages[] = ['debug', 'OpenAPI: no response schema for ' . $where . ': ' . $ex->getMessage()];
                }
            }
            return $ok + ['content' => ['application/json' => ['schema' => SchemaDeriver::jsonNode($schema)]]];
        }
        if (is_a($name, StreamingResponseEntity::class, true)) {
            return $ok + ['content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]];
        }
        if (is_a($name, ResponseEntity::class, true) || is_a($name, JsonSerializable::class, true)) {
            return $ok + ['content' => ['application/json' => ['schema' => new \stdClass()]]];
        }
        if (is_a($name, SplFileInfo::class, true)) {
            return $ok + [
                'headers' => ['Content-Disposition' => ['description' => 'attachment', 'schema' => ['type' => 'string']]],
                'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]],
            ];
        }
        if (is_a($name, View::class, true)) {
            return $ok + ['content' => ['text/html' => ['schema' => ['type' => 'string']]]];
        }
        $this->messages[] = ['warning', 'OpenAPI: ' . $where . ' returns ' . $name
            . ', which is not rendered as JSON (see DefaultResponseRenderer); describe it with #[ApiResponse]'];
        return $ok + ['content' => ['application/json' => ['schema' => new \stdClass()]]];
    }

    private static function reason(string $status): string {
        return match (true) {
            $status === 'default' => 'Error',
            str_starts_with($status, '2') => 'OK',
            str_starts_with($status, '3') => 'Redirect',
            str_starts_with($status, '4') => 'Client error',
            str_starts_with($status, '5') => 'Server error',
            default => 'Response',
        };
    }

    // ------------------------------------------------------------ security

    /** @return array|null the operation's "security", null to inherit nothing */
    private function security(ReflectionMethod $method): ?array {
        $attrs = $method->getAttributes(SecurityRequirement::class);
        if ($attrs === []) {
            $attrs = $method->getDeclaringClass()->getAttributes(SecurityRequirement::class);
        }
        if ($attrs !== []) {
            $out = [];
            foreach ($attrs as $attr) {
                /** @var SecurityRequirement $req */
                $req = $attr->newInstance();
                if ($req->scheme === '') {
                    return [];
                }
                if (!isset($this->schemes()[$req->scheme])) {
                    throw OpenApiConfig::invalid($method->getDeclaringClass()->getName() . '::' . $method->getName()
                        . '(): #[SecurityRequirement] names scheme "' . $req->scheme
                        . '", which no SecuritySchemeProvider declares');
                }
                $out[] = [$req->scheme => array_values(array_map('strval', $req->scopes))];
            }
            return $out;
        }
        $defaults = [];
        foreach ($this->schemeProviders as $provider) {
            foreach ($provider->defaultRequirements() as $req) {
                $defaults[] = $req;
            }
        }
        return $defaults === [] ? null : $defaults;
    }

    /** @return array<string, array> */
    private function schemes(): array {
        $out = [];
        foreach ($this->schemeProviders as $provider) {
            foreach ($provider->securitySchemes() as $name => $scheme) {
                if (isset($out[$name]) && $out[$name] !== $scheme) {
                    throw OpenApiConfig::invalid('OpenAPI security scheme "' . $name . '" is declared twice');
                }
                $out[(string)$name] = $scheme;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    // ------------------------------------------------------------ document parts

    private function info(?ApiVersion $version): array {
        $info = [
            'title' => $this->config->title !== '' ? $this->config->title : ($this->appName !== '' ? $this->appName : 'API'),
            'version' => $this->config->version !== '' ? $this->config->version : ($this->appVersion !== '' ? $this->appVersion : '0.0.0'),
        ];
        $description = $this->config->description;
        if ($version !== null) {
            $deprecation = $this->versioning->getDeprecation($version);
            if ($deprecation !== null) {
                $line = 'API version ' . self::shortVersion($version) . ' is deprecated'
                    . ($deprecation->sunsetAt !== null ? '; sunset ' . $deprecation->sunsetAt->format('Y-m-d') : '')
                    . ($deprecation->link !== null ? '; see ' . $deprecation->link : '') . '.';
                $description = trim($description . "\n\n" . $line);
            }
            $info['x-api-version'] = self::shortVersion($version);
        }
        if ($description !== '') {
            $info['description'] = $description;
        }
        return $info;
    }

    private function servers(): array {
        if ($this->config->servers) {
            return $this->config->servers;
        }
        $ctx = '/' . trim($this->contextPath, '/');
        return $ctx === '/' ? [] : [['url' => $ctx]];
    }

    private function components(array $paths): array {
        $components = [];
        $schemas = $this->mergeSchemas();
        $responses = [];
        if ($this->config->defaultErrorResponses && $this->errorProvider !== null) {
            $used = [];
            array_walk_recursive($paths, function ($v, $k) use (&$used) {
                if ($k === '$ref' && is_string($v) && str_starts_with($v, '#/components/responses/')) {
                    $used[substr($v, strlen('#/components/responses/'))] = true;
                }
            });
            $statuses = ['BadRequest' => 400, 'NotFound' => 404, 'UnsupportedMediaType' => 415, 'InternalError' => 500];
            foreach ($statuses as $name => $status) {
                if (!isset($used[$name])) {
                    continue;
                }
                $error = $this->errorProvider->errorResponse($status);
                $responses[$name] = [
                    'description' => match ($status) {
                        400 => 'Bad request', 404 => 'Not found', 415 => 'Unsupported media type', default => 'Internal error',
                    },
                    'content' => [$error['mediaType'] => ['schema' => $error['schema']]],
                ];
            }
            if ($responses) {
                foreach ($this->errorProvider->components() as $name => $schema) {
                    if (isset($schemas[$name])) {
                        throw new WinterException('OpenAPI component "' . $name . '" of the error schema provider '
                            . 'clashes with an application schema; rename it with #[Schema(name:)]')
                            ->withWinterErrorCode(OpenApiError::COMPONENT_NAME_CLASH);
                    }
                    $schemas[$name] = $schema;
                }
            }
        }
        if ($schemas) {
            ksort($schemas, SORT_STRING);
            $components['schemas'] = $schemas;
        }
        if ($responses) {
            ksort($responses, SORT_STRING);
            $components['responses'] = $responses;
        }
        $schemes = $this->schemes();
        if ($schemes) {
            $components['securitySchemes'] = $schemes;
        }
        return $components;
    }

    /** @var array<string, array<string, string>> mode => def name => final component name */
    private array $finalNames = [];

    /**
     * Merges every mode's definitions into components/schemas. INPUT names
     * win: the same class described in another mode (its JSON shape
     * differs) gets a suffix (Response for TYPED_BODY, Json for OUTPUT,
     * Body for REST_BODY).
     */
    private function mergeSchemas(): array {
        $this->finalNames = [];
        $out = [];
        $suffix = ['INPUT' => 'Input', 'TYPED_BODY' => 'Response', 'OUTPUT' => 'Json', 'REST_BODY' => 'Body'];
        foreach (['INPUT', 'TYPED_BODY', 'OUTPUT', 'REST_BODY'] as $mode) {
            if (!isset($this->derivers[$mode])) {
                continue;
            }
            foreach ($this->derivers[$mode]->getDefs() as $name => $schema) {
                $final = (string)$name;
                if (isset($out[$final])) {
                    $final .= $suffix[$mode];
                    $n = 2;
                    while (isset($out[$final])) {
                        $final = $name . $suffix[$mode] . $n++;
                    }
                }
                $this->finalNames[$mode][(string)$name] = $final;
                $out[$final] = $schema;
            }
        }
        foreach ($out as $final => $schema) {
            $out[$final] = $this->resolveModeRefs($schema);
        }
        return $out;
    }

    /** Replaces mode placeholder refs with final component refs. */
    private function resolveModeRefs(mixed $node): mixed {
        if ($node instanceof \stdClass) {
            return $node;
        }
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                if ($k === '$ref' && is_string($v) && str_starts_with($v, self::MODE_PREFIX)) {
                    [$mode, $name] = explode('/', substr($v, strlen(self::MODE_PREFIX)), 2);
                    $node[$k] = '#/components/schemas/' . ($this->finalNames[$mode][$name] ?? $name);
                } else {
                    $node[$k] = $this->resolveModeRefs($v);
                }
            }
        }
        return $node;
    }

    private function deriver(SchemaMode $mode): OpenApiSchemaDeriver {
        return $this->derivers[$mode->name] ??= new OpenApiSchemaDeriver(
            $mode,
            self::MODE_PREFIX . $mode->name . '/',
            $mode === SchemaMode::INPUT ? $this->contributors : [],
            $this->explicitNames
        );
    }

    // ------------------------------------------------------------ helpers

    /**
     * @template T
     * @param class-string<T> $attribute
     * @return T|null
     */
    private static function attr(ReflectionMethod $method, string $attribute): ?object {
        $a = $method->getAttributes($attribute)[0] ?? null;
        return $a?->newInstance();
    }

    private static function classAttr(ReflectionClass $class, string $attribute): ?object {
        $a = $class->getAttributes($attribute)[0] ?? null;
        return $a?->newInstance();
    }

    private static function paramAttr(ReflectionParameter $param): ?Param {
        $a = $param->getAttributes(Param::class)[0] ?? null;
        return $a?->newInstance();
    }

    /** The PHPDoc text after the summary paragraph and before the first tag. */
    public static function docDescription(string|false $doc): string {
        if ($doc === false || $doc === '') {
            return '';
        }
        $lines = [];
        foreach (preg_split('/\R/', $doc) as $line) {
            $line = preg_replace('/^\s*(\/\*\*|\*\/|\*)\s?/', '', rtrim($line));
            $line = (string)preg_replace('/\*\/$/', '', (string)$line);
            if (str_starts_with(ltrim($line), '@')) {
                break;
            }
            $lines[] = rtrim($line);
        }
        $text = trim(implode("\n", $lines));
        $parts = preg_split('/\n\s*\n/', $text, 2);
        return trim($parts[1] ?? '');
    }

    /** "order_get" in the configured style. */
    public static function styleId(string $style, string $classShortName, string $methodName): string {
        return match ($style) {
            'method' => $methodName,
            'snake' => McpToolDefinitionFactory::deriveName($classShortName, $methodName),
            default => lcfirst(str_replace(' ', '', ucwords(str_replace('_',
                ' ', McpToolDefinitionFactory::deriveName($classShortName, $methodName))))),
        };
    }

    public static function isValidOperationId(string $id): bool {
        return preg_match(self::OPERATION_ID_REGEX, $id) === 1;
    }
}
