<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use BackedEnum;
use Closure;
use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\mcp\schema\PhpDocTypeParser;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\StereoType;
use dev\winterframework\stereotype\web\client\HttpExchange;
use dev\winterframework\stereotype\web\client\ResponseBody;
use dev\winterframework\stereotype\web\client\StreamExchange;
use dev\winterframework\stereotype\web\CookieValue;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestHeader;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\web\client\StreamDecoder;
use dev\winterframework\web\client\StreamExchangeResult;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\ResponseEntity;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

/**
 * Reflection of an #[HttpExchange] interface to its {@see ExchangeClientDefinition}
 * (2.4+). Pure: no container, no I/O beyond reading the interface source for
 * PHPDoc imports. Every per-interface and per-method startup error of the
 * declarative HTTP clients is raised here, with an HTTPCL code; messages name
 * the interface, the method and the rule, never a configured value.
 */
final class ExchangeMethodFactory {

    private const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];
    private const HTTP_METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
    private const SCALARS = ['int', 'float', 'bool', 'string'];
    private const PLACEHOLDER = '#\{([A-Za-z0-9_]+)\}#';

    private function __construct() {
    }

    /**
     * @param Closure(string): ?string|null $property resolves a ${key} placeholder; null value = missing key
     * @throws WinterException
     */
    public static function forInterface(string $interface, ?Closure $property = null): ExchangeClientDefinition {
        if (!interface_exists($interface) && !class_exists($interface)) {
            throw new WinterException('#[HttpExchange] type ' . $interface . ' not found')->withWinterErrorCode(HttpClError::NOT_AN_INTERFACE);
        }
        $ref = new ReflectionClass($interface);
        $where = $ref->getName();
        if (!$ref->isInterface()) {
            throw new WinterException('#[HttpExchange] must be on an interface (' . $where
                . '); for a class write the calls with RestTemplate')
                ->withWinterErrorCode(HttpClError::NOT_AN_INTERFACE);
        }
        $classAttr = self::exchangeAttributes($ref->getAttributes(HttpExchange::class, ReflectionAttribute::IS_INSTANCEOF));
        if (count($classAttr) !== 1) {
            throw new WinterException('interface ' . $where
                . ' needs exactly one #[HttpExchange] attribute')->withWinterErrorCode(HttpClError::EXCHANGE_ATTRIBUTE_MISSING);
        }
        $cls = $classAttr[0];
        if ($cls->method !== '') {
            throw new WinterException('#[HttpExchange] on interface ' . $where
                . ' cannot set method; set it on each method')->withWinterErrorCode(HttpClError::EXCHANGE_ATTRIBUTE_MISSING);
        }
        $group = $cls->client !== '' ? $cls->client : 'default';
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $group)) {
            throw new WinterException('invalid client group name on ' . $where)->withWinterErrorCode(HttpClError::GROUP_CONFIG_INVALID);
        }
        $beanName = $cls->name !== '' ? $cls->name : lcfirst($ref->getShortName());

        $classUrl = self::resolve($cls->url, $property, $where);
        $absoluteBase = null;
        $classPath = '';
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $classUrl) || str_starts_with($classUrl, '//')) {
            self::assertBaseUrl($classUrl, 'class url of ' . $where);
            $absoluteBase = rtrim($classUrl, '/');
        } else {
            self::assertTemplate($classUrl, 'class url of ' . $where);
            $classPath = $classUrl;
        }
        $classHeaders = self::resolveHeaders($cls->headers, $property, $where);

        $methods = [];
        foreach ($ref->getMethods() as $m) {
            $methods[$m->getName()] = self::forMethod($ref, $m, $cls, $classPath, $classHeaders, $property);
        }
        ksort($methods);
        return new ExchangeClientDefinition($ref->getName(), $beanName, $group, $absoluteBase, $methods);
    }

    /**
     * A base URL: http/https with a host, no userinfo, no query or fragment,
     * no {placeholders}.
     *
     * @throws WinterException
     */
    public static function assertBaseUrl(string $url, string $where): void {
        $p = parse_url($url);
        $scheme = strtolower((string)($p['scheme'] ?? ''));
        if ($p === false || ($scheme !== 'http' && $scheme !== 'https') || ($p['host'] ?? '') === '') {
            throw new WinterException($where . ' must be an http or https URL with a host')->withWinterErrorCode(HttpClError::URL_INVALID);
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new WinterException($where . ' must not carry user information')->withWinterErrorCode(HttpClError::URL_INVALID);
        }
        if (isset($p['query']) || isset($p['fragment']) || str_contains($url, '{') || str_contains($url, '}')) {
            throw new WinterException($where . ' must not carry a query, fragment or placeholder')->withWinterErrorCode(HttpClError::URL_INVALID);
        }
        self::assertTemplate((string)($p['path'] ?? ''), $where);
    }

    /**
     * A relative path template: no "." or ".." segments, no "?", "#" or "//",
     * no scheme, and only well-formed {name} placeholders.
     *
     * @throws WinterException
     */
    public static function assertTemplate(string $path, string $where): void {
        if ($path === '') {
            return;
        }
        if (str_contains($path, '?') || str_contains($path, '#') || str_contains($path, '//')
            || str_contains($path, '\\') || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $path)
            || preg_match('/[\x00-\x20\x7f]/', $path)) {
            throw new WinterException($where . ' must be a relative path without "?", "#", "//",'
                . ' a scheme or whitespace')->withWinterErrorCode(HttpClError::URL_INVALID);
        }
        foreach (explode('/', $path) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '.' || $decoded === '..') {
                throw new WinterException($where . ' must not contain "." or ".." segments')->withWinterErrorCode(HttpClError::URL_INVALID);
            }
        }
        $rest = (string)preg_replace(self::PLACEHOLDER, '', $path);
        if (str_contains($rest, '{') || str_contains($rest, '}')) {
            throw new WinterException($where . ' has a malformed {placeholder}')->withWinterErrorCode(HttpClError::URL_INVALID);
        }
    }

    /** Joins path parts with exactly one "/" between them. */
    public static function joinPath(string ...$parts): string {
        $out = '';
        foreach ($parts as $part) {
            if ($part === '' || $part === '/') {
                continue;
            }
            $out = rtrim($out, '/') . '/' . ltrim($part, '/');
        }
        return $out;
    }

    /**
     * @param array<string, string> $classHeaders
     * @throws WinterException
     */
    private static function forMethod(
        ReflectionClass $iface,
        ReflectionMethod $m,
        HttpExchange $cls,
        string $classPath,
        array $classHeaders,
        ?Closure $property
    ): ExchangeMethod {
        $where = $iface->getName() . '::' . $m->getName() . '()';
        $attrs = self::exchangeAttributes($m->getAttributes(HttpExchange::class, ReflectionAttribute::IS_INSTANCEOF));
        if (count($attrs) !== 1 || $attrs[0]->method === '') {
            throw new WinterException($where . ' needs exactly one exchange attribute'
                . ' (#[GetExchange], #[PostExchange], ... or #[HttpExchange] with a method)')->withWinterErrorCode(HttpClError::EXCHANGE_ATTRIBUTE_MISSING);
        }
        $ex = $attrs[0];
        $httpMethod = strtoupper($ex->method);
        if (!in_array($httpMethod, self::HTTP_METHODS, true)) {
            throw new WinterException($where . ' uses an unsupported HTTP method')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        if ($m->isStatic()) {
            throw new WinterException($where . ' is static; HTTP client methods must not be')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        if ($m->returnsReference()) {
            throw new WinterException($where . ' returns by reference')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }

        // Aspects: only #[Retryable]; any other stereotype on the method stops startup.
        $retryable = null;
        $decoder = 'raw';
        $responseBody = null;
        foreach ($m->getAttributes() as $a) {
            $name = $a->getName();
            if (is_a($name, HttpExchange::class, true)) {
                continue;
            }
            if ($name === Retryable::class) {
                $retryable = $a->newInstance();
                continue;
            }
            if ($name === StreamExchange::class) {
                $decoder = $a->newInstance()->decoder;
                continue;
            }
            if ($name === ResponseBody::class) {
                $responseBody = $a->newInstance()->type;
                continue;
            }
            if (is_a($name, StereoType::class, true) || str_starts_with($name, 'dev\\winterframework\\')) {
                $short = substr($name, (int)strrpos($name, '\\') + 1);
                throw new WinterException('#[' . $short . '] on ' . $where
                    . ': only #[Retryable] is supported on #[HttpExchange] interfaces in 2.4;'
                    . ' put the call in a Service method to use other aspects')->withWinterErrorCode(HttpClError::UNSUPPORTED_ASPECT);
            }
        }

        $idempotent = $ex->idempotent ?? in_array($httpMethod, self::IDEMPOTENT_METHODS, true);
        if ($retryable !== null) {
            if ($retryable->fallbackMethod !== '') {
                throw new WinterException('#[Retryable(fallbackMethod)] on ' . $where
                    . ' is not supported on #[HttpExchange] interfaces; catch the failure in the calling Service')->withWinterErrorCode(HttpClError::UNSUPPORTED_ASPECT);
            }
            if (($httpMethod === 'POST' || $httpMethod === 'PATCH') && $ex->idempotent !== true) {
                throw new WinterException('#[Retryable] on ' . $httpMethod . ' ' . $where
                    . ': set idempotent: true if the server de-duplicates')->withWinterErrorCode(HttpClError::RETRY_NOT_IDEMPOTENT);
            }
        }

        $methodUrl = self::resolve($ex->url, $property, $where);
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $methodUrl) || str_starts_with($methodUrl, '//')) {
            throw new WinterException('url of ' . $where . ' must be relative to the client base URL')->withWinterErrorCode(HttpClError::URL_INVALID);
        }
        self::assertTemplate($methodUrl, 'url of ' . $where);
        $template = self::joinPath($classPath, $methodUrl);

        $returns = self::returnSpec($iface, $m, $responseBody, $where);
        if ($ex->nullOn404 && !$returns['nullable']) {
            throw new WinterException('nullOn404 on ' . $where . ' needs a nullable return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        if ($returns['kind'] !== 'stream' && $decoder !== 'raw') {
            throw new WinterException('#[StreamExchange] on ' . $where
                . ' needs the StreamExchangeResult return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        if ($returns['kind'] === 'stream') {
            self::assertDecoder($decoder, $where);
        }

        $bindings = self::bindings($m, $where);
        self::checkBindings($bindings, $template, $httpMethod, $returns, $where);

        $headers = array_merge($classHeaders, self::resolveHeaders($ex->headers, $property, $where));
        $accept = $ex->accept !== [] ? array_values(array_map('strval', $ex->accept)) : ($cls->accept !== [] ? array_values(array_map('strval', $cls->accept)) : []);
        foreach ($accept as $value) {
            self::assertHeaderValue('Accept', $value, $where);
        }
        $contentType = $ex->contentType ?? $cls->contentType;
        if ($contentType !== null) {
            self::assertHeaderValue('Content-Type', $contentType, $where);
        }
        $hasForm = false;
        foreach ($bindings as $b) {
            $hasForm = $hasForm || $b['kind'] === ExchangeMethod::BIND_FORM;
        }
        if ($hasForm) {
            $contentType = 'application/x-www-form-urlencoded';
        }

        return new ExchangeMethod(
            $iface->getName(),
            $m->getName(),
            $httpMethod,
            $template,
            $headers,
            $accept,
            $contentType,
            $bindings,
            $returns,
            $ex->nullOn404,
            $idempotent,
            $retryable,
            $decoder
        );
    }

    /**
     * @param ReflectionAttribute[] $attrs
     * @return HttpExchange[]
     */
    private static function exchangeAttributes(array $attrs): array {
        return array_map(fn(ReflectionAttribute $a) => $a->newInstance(), $attrs);
    }

    /** @return list<array{kind: string, name: string, index: int, required: bool, hasDefault: bool, default: mixed}> */
    private static function bindings(ReflectionMethod $m, string $where): array {
        $out = [];
        foreach ($m->getParameters() as $p) {
            $pw = '$' . $p->getName() . ' of ' . $where;
            if ($p->isPassedByReference() || $p->isVariadic()) {
                throw new WinterException('by-reference or variadic parameter ' . $pw)->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
            }
            $hasDefault = $p->isDefaultValueAvailable();
            $default = null;
            if ($hasDefault) {
                $default = $p->getDefaultValue();
                if (is_object($default) && !$p->isDefaultValueConstant()) {
                    throw new WinterException('parameter ' . $pw
                        . ' has an object default; use null or a scalar')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
                }
            }
            $found = [];
            foreach ($p->getAttributes() as $a) {
                $an = $a->getName();
                if (in_array($an, [PathVariable::class, RequestParam::class, RequestHeader::class, CookieValue::class,
                    RequestBody::class], true)) {
                    $found[] = $a;
                }
            }
            if (count($found) > 1) {
                throw new WinterException('parameter ' . $pw . ' has more than one binding attribute')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
            }
            $type = $p->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;
            $nullable = $type === null || $type->allowsNull();
            $binding = ['kind' => '', 'name' => $p->getName(), 'index' => $p->getPosition(),
                'required' => !$nullable && !$hasDefault, 'hasDefault' => $hasDefault, 'default' => $default];

            if ($found === []) {
                $binding['kind'] = match (true) {
                    $typeName === CancellationToken::class => ExchangeMethod::BIND_CANCEL,
                    $typeName === 'callable' || $typeName === Closure::class => ExchangeMethod::BIND_CALLBACK,
                    $typeName !== null && is_a($typeName, StreamDecoder::class, true) => ExchangeMethod::BIND_DECODER,
                    $typeName === HttpHeaders::class => ExchangeMethod::BIND_HEADERS,
                    default => throw new WinterException('parameter ' . $pw
                        . ' needs #[PathVariable], #[RequestParam], #[RequestHeader], #[CookieValue] or #[RequestBody]')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE),
                };
                $out[] = $binding;
                continue;
            }
            $attr = $found[0]->newInstance();
            $attrName = property_exists($attr, 'name') ? trim((string)$attr->name) : '';
            $binding['name'] = $attrName !== '' ? $attrName : $p->getName();
            if ($attr instanceof RequestBody) {
                $binding['kind'] = ExchangeMethod::BIND_BODY;
                $binding['required'] = !$nullable && !$hasDefault;
            } elseif ($attr instanceof PathVariable) {
                $binding['kind'] = ExchangeMethod::BIND_PATH;
                self::assertSimpleType($type, $pw, false);
                $binding['required'] = true;
            } elseif ($attr instanceof RequestParam) {
                $binding['kind'] = match ($attr->source) {
                    'post' => ExchangeMethod::BIND_FORM,
                    'header' => ExchangeMethod::BIND_HEADER,
                    'cookie' => ExchangeMethod::BIND_COOKIE,
                    'request', 'get' => ExchangeMethod::BIND_QUERY,
                    default => throw new WinterException('parameter ' . $pw
                        . ' has an unknown #[RequestParam] source')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE),
                };
                self::assertSimpleType($type, $pw, $binding['kind'] === ExchangeMethod::BIND_QUERY
                    || $binding['kind'] === ExchangeMethod::BIND_FORM);
                $binding['required'] = $attr->required && !$nullable && !$hasDefault;
            } elseif ($attr instanceof RequestHeader) {
                if ($attrName === '') {
                    if ($typeName !== 'array' && $typeName !== HttpHeaders::class) {
                        throw new WinterException('#[RequestHeader] without a name on '
                            . $pw . ' needs an array or HttpHeaders parameter')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
                    }
                    $binding['kind'] = ExchangeMethod::BIND_HEADERS;
                } else {
                    self::assertSimpleType($type, $pw, false);
                    self::assertHeaderName($attrName, $where);
                    $binding['kind'] = ExchangeMethod::BIND_HEADER;
                }
                $binding['required'] = $attr->required && !$nullable && !$hasDefault;
            } elseif ($attr instanceof CookieValue) {
                self::assertSimpleType($type, $pw, false);
                $binding['kind'] = ExchangeMethod::BIND_COOKIE;
                $binding['required'] = $attr->required && !$nullable && !$hasDefault;
            }
            if ($binding['kind'] === ExchangeMethod::BIND_HEADER) {
                self::assertHeaderName($binding['name'], $where);
            }
            $out[] = $binding;
        }
        return $out;
    }

    /**
     * @param list<array{kind: string, name: string}> $bindings
     * @param array{kind: string} $returns
     */
    private static function checkBindings(array $bindings, string $template, string $httpMethod, array $returns, string $where): void {
        preg_match_all(self::PLACEHOLDER, $template, $mm);
        $placeholders = $mm[1];
        $dupes = array_diff_assoc($placeholders, array_unique($placeholders));
        if ($dupes !== []) {
            throw new WinterException('path template of ' . $where
                . ' repeats {' . reset($dupes) . '}')->withWinterErrorCode(HttpClError::PATH_VARIABLE_MISMATCH);
        }
        $counts = [];
        foreach ($bindings as $b) {
            $counts[$b['kind']] = ($counts[$b['kind']] ?? 0) + 1;
        }
        $pathNames = [];
        foreach ($bindings as $b) {
            if ($b['kind'] === ExchangeMethod::BIND_PATH) {
                if (in_array($b['name'], $pathNames, true)) {
                    throw new WinterException('two #[PathVariable] parameters named "'
                        . $b['name'] . '" on ' . $where)->withWinterErrorCode(HttpClError::PATH_VARIABLE_MISMATCH);
                }
                $pathNames[] = $b['name'];
            }
        }
        $missing = array_diff($placeholders, $pathNames);
        $extra = array_diff($pathNames, $placeholders);
        if ($missing !== [] || $extra !== []) {
            throw new WinterException('path template of ' . $where . ' and its #[PathVariable]'
                . ' parameters do not match' . ($missing !== [] ? '; no parameter for {' . implode('}, {', $missing) . '}' : '')
                . ($extra !== [] ? '; no {placeholder} for ' . implode(', ', $extra) : ''))->withWinterErrorCode(HttpClError::PATH_VARIABLE_MISMATCH);
        }
        if (($counts[ExchangeMethod::BIND_BODY] ?? 0) > 1) {
            throw new WinterException($where . ' has more than one #[RequestBody]')->withWinterErrorCode(HttpClError::BODY_DECLARATION_INVALID);
        }
        $hasBody = isset($counts[ExchangeMethod::BIND_BODY]);
        $hasForm = isset($counts[ExchangeMethod::BIND_FORM]);
        if ($hasBody && $hasForm) {
            throw new WinterException($where
                . ' combines #[RequestBody] with #[RequestParam(source: \'post\')] form parameters')->withWinterErrorCode(HttpClError::BODY_DECLARATION_INVALID);
        }
        if (($hasBody || $hasForm) && ($httpMethod === 'GET' || $httpMethod === 'HEAD')) {
            throw new WinterException($httpMethod . ' ' . $where . ' cannot send a body')->withWinterErrorCode(HttpClError::BODY_DECLARATION_INVALID);
        }
        $stream = $returns['kind'] === 'stream';
        if (($counts[ExchangeMethod::BIND_CALLBACK] ?? 0) !== ($stream ? 1 : 0)) {
            throw new WinterException($stream
                ? $where . ' returns StreamExchangeResult and needs exactly one callable item parameter'
                : 'a callable parameter on ' . $where . ' needs the StreamExchangeResult return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        if (!$stream && isset($counts[ExchangeMethod::BIND_DECODER])) {
            throw new WinterException('a StreamDecoder parameter on ' . $where
                . ' needs the StreamExchangeResult return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        if (($counts[ExchangeMethod::BIND_CANCEL] ?? 0) > 1 || ($counts[ExchangeMethod::BIND_DECODER] ?? 0) > 1) {
            throw new WinterException($where . ' has more than one CancellationToken or StreamDecoder parameter')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
    }

    /** @return array{kind: string, nullable: bool, class?: string, scalar?: string, of?: array, body?: array} */
    private static function returnSpec(ReflectionClass $iface, ReflectionMethod $m, ?string $responseBody, string $where): array {
        $type = $m->getReturnType();
        if ($type === null) {
            throw new WinterException($where . ' needs a declared return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        [$name, $nullable] = self::singleType($type, $where);
        if ($responseBody !== null && $name !== ResponseEntity::class) {
            throw new WinterException('#[ResponseBody] on ' . $where . ' needs the ResponseEntity return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        $doc = PhpDocTypeParser::returnTag($m->getDocComment());
        $spec = match (true) {
            $name === 'void' => ['kind' => 'void'],
            $name === 'null' => throw new WinterException($where . ' returns null only')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE),
            $name === 'string' => ['kind' => 'string'],
            $name === 'int' || $name === 'float' || $name === 'bool' => ['kind' => 'scalar', 'scalar' => $name],
            $name === 'array' => self::arraySpec($doc['type'] ?? null, $iface, $where),
            $name === ResponseEntity::class => ['kind' => 'entity',
                'body' => $responseBody === null ? ['kind' => 'array', 'nullable' => true]
                    : self::docSpec($responseBody, $iface, $where) + ['nullable' => true]],
            $name === StreamExchangeResult::class => ['kind' => 'stream'],
            $name === HttpHeaders::class => ['kind' => 'headers'],
            in_array($name, ['mixed', 'object', 'iterable', 'callable', 'never', 'static', 'self', 'false', 'true'], true)
                || is_a($name, \Traversable::class, true)
                => throw new WinterException($where . ' has an unsupported return type ' . $name)->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE),
            enum_exists($name) => is_a($name, BackedEnum::class, true) ? ['kind' => 'enum', 'class' => $name]
                : throw new WinterException($where . ' returns a unit enum; use a backed enum')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE),
            class_exists($name) && !(new ReflectionClass($name))->isAbstract() => ['kind' => 'dto', 'class' => $name],
            default => throw new WinterException($where . ' has an unsupported return type ' . $name)->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE),
        };
        $spec['nullable'] = $nullable;
        if ($nullable && in_array($spec['kind'], ['void', 'stream', 'headers', 'entity'], true)) {
            throw new WinterException($where . ' cannot return a nullable ' . $name)->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        return $spec;
    }

    /** @return array{kind: string} */
    private static function arraySpec(?string $doc, ReflectionClass $iface, string $where): array {
        if ($doc === null || $doc === '') {
            return ['kind' => 'array'];
        }
        $spec = self::docSpec($doc, $iface, $where);
        return $spec['kind'] === 'list' || $spec['kind'] === 'map' || $spec['kind'] === 'array' ? $spec : ['kind' => 'array'];
    }

    /** A PHPDoc or #[ResponseBody] type to a body spec: class, list<Dto>, array<string, Dto> or plain array. */
    private static function docSpec(string $type, ReflectionClass $iface, string $where): array {
        $node = PhpDocTypeParser::parse($type, $iface);
        if ($node['kind'] === 'union') {
            $parts = array_values(array_filter($node['of'], fn(array $n) => $n['kind'] !== 'null'));
            $node = count($parts) === 1 ? $parts[0] : ['kind' => 'untyped'];
        }
        return match ($node['kind']) {
            'class' => enum_exists($node['name'])
                ? (is_a($node['name'], BackedEnum::class, true) ? ['kind' => 'enum', 'class' => $node['name']]
                    : throw new WinterException($where . ' maps to a unit enum')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE))
                : ['kind' => 'dto', 'class' => $node['name']],
            'scalar' => $node['name'] === 'string' ? ['kind' => 'string'] : ['kind' => 'scalar', 'scalar' => $node['name']],
            'list', 'map' => ($node['of']['kind'] ?? '') === 'class' && class_exists($node['of']['name'])
                && !enum_exists($node['of']['name'])
                ? ['kind' => $node['kind'], 'class' => $node['of']['name']]
                : ['kind' => 'array'],
            'shape' => ['kind' => 'array'],
            default => throw new WinterException($where . ' has a response type that'
                . ' cannot be read: ' . self::safeType($type))->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE),
        };
    }

    /** @return array{0: string, 1: bool} type name and nullability; unions other than ?T are refused */
    private static function singleType(ReflectionType $type, string $where): array {
        if ($type instanceof ReflectionIntersectionType) {
            throw new WinterException($where . ' has an intersection return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        if ($type instanceof ReflectionUnionType) {
            $names = [];
            foreach ($type->getTypes() as $t) {
                if (!$t instanceof ReflectionNamedType) {
                    throw new WinterException($where . ' has an unsupported union return type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
                }
                if ($t->getName() !== 'null') {
                    $names[] = $t->getName();
                }
            }
            if (count($names) !== 1) {
                throw new WinterException($where . ' has a union return type; declare one type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
            }
            return [$names[0], true];
        }
        /** @var ReflectionNamedType $type */
        return [$type->getName(), $type->allowsNull() && $type->getName() !== 'null' && $type->getName() !== 'mixed'];
    }

    private static function assertSimpleType(?ReflectionType $type, string $pw, bool $allowArray): void {
        if ($type === null) {
            return;
        }
        if (!$type instanceof ReflectionNamedType) {
            throw new WinterException('parameter ' . $pw . ' needs one scalar type')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        $n = $type->getName();
        if (in_array($n, self::SCALARS, true) || ($allowArray && $n === 'array') || is_a($n, BackedEnum::class, true)) {
            return;
        }
        throw new WinterException('parameter ' . $pw . ' must be int, float, bool, string'
            . ($allowArray ? ', array' : '') . ' or a backed enum')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
    }

    private static function assertDecoder(string $decoder, string $where): void {
        if (in_array($decoder, ['raw', 'sse', 'ndjson'], true)) {
            return;
        }
        if (!class_exists($decoder) || !is_a($decoder, StreamDecoder::class, true)) {
            throw new WinterException('#[StreamExchange] on ' . $where
                . ' names an unknown decoder; use raw, sse, ndjson or a StreamDecoder class')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        $ctor = (new ReflectionClass($decoder))->getConstructor();
        if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
            throw new WinterException('decoder of ' . $where . ' needs a no-argument constructor')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
    }

    private static function assertHeaderName(string $name, string $where): void {
        if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name)) {
            throw new WinterException('invalid header name on ' . $where)->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
    }

    private static function assertHeaderValue(string $name, string $value, string $where): void {
        self::assertHeaderName($name, $where);
        if (strpbrk($value, "\r\n\0") !== false) {
            throw new WinterException('header ' . $name . ' on ' . $where . ' contains CR/LF')->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
    }

    /**
     * @param array<mixed, mixed> $headers
     * @return array<string, string>
     */
    private static function resolveHeaders(array $headers, ?Closure $property, string $where): array {
        $out = [];
        foreach ($headers as $name => $value) {
            $name = (string)$name;
            $value = self::resolve((string)$value, $property, $where);
            self::assertHeaderValue($name, $value, $where);
            $out[$name] = $value;
        }
        return $out;
    }

    /** Resolves ${key} placeholders; a missing key stops startup naming the key, never a value. */
    public static function resolve(string $value, ?Closure $property, string $where): string {
        if (!str_contains($value, '${')) {
            return $value;
        }
        return (string)preg_replace_callback('/\$\{([^}]+)\}/', function (array $m) use ($property, $where): string {
            $key = trim($m[1]);
            $resolved = null;
            try {
                $resolved = $property === null ? null : $property($key);
            } catch (Throwable) {
                $resolved = null;
            }
            if ($resolved === null || is_array($resolved)) {
                throw new WinterException('property "' . $key . '" used by ' . $where . ' is not set')->withWinterErrorCode(HttpClError::URL_INVALID);
            }
            return (string)$resolved;
        }, $value);
    }

    private static function safeType(string $type): string {
        return substr((string)preg_replace('/[^A-Za-z0-9_\\\\<>,\[\]{}:? |-]/', '', $type), 0, 120);
    }

}
