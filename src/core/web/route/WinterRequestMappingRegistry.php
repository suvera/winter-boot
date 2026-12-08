<?php
declare(strict_types=1);

namespace dev\winterframework\core\web\route;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\web\MatchedRequestMapping;
use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\exception\DuplicatePathException;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\util\UriPath;
use dev\winterframework\stereotype\util\UriPathPart;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\version\ApiVersion;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\version\ApiVersionRequirement;
use ReflectionNamedType;

final class WinterRequestMappingRegistry implements VersionedRequestMappingRegistry {
    use Wlf4p;

    /**
     * Upper bound on the resolved-path cache. Paths with variables are
     * unbounded (/users/{id}), so the oldest entries are dropped beyond it.
     */
    public const MAX_CACHED_PATHS = 1024;

    /*
     * Intentionally static: routes are process-wide, built once at boot and
     * identical for every request (Swoole workers run one context each).
     * Nothing per-request lives here; $cachedPaths only caches lookups and
     * is capped. Known limitation: a second registry in the same process
     * reuses the first one's routes (see the constructor), so building two
     * application contexts in one process is not supported.
     */

    /**
     * @var RequestMapping[]
     */
    private static array $byId = [];

    /**
     * @var RequestMapping[][]
     */
    private static array $byUriMethod = [];

    /**
     * @var RequestMapping[][]
     */
    private static array $byRegex = [];

    /**
     * @var array
     */
    private static array $fullTextIndex = [];

    /**
     * @var array
     */
    private static array $cachedPaths = [];

    /**
     * 2.4+: the route regex and owner per normalized path and HTTP method.
     * Versions of one path must share one regex (same variable names and
     * types), so they meet on one trie leaf and selection never depends on
     * registration order.
     *
     * @var array<string, array<string, array{0: string, 1: RequestMapping}>>
     */
    private static array $versionShape = [];

    /** `winter.web.apiVersion.*` (2.4+); null = versioning off. Immutable after boot. */
    private ?ApiVersioning $apiVersioning = null;

    public function __construct(
        private ApplicationContextData $ctxData,
        private ApplicationContext $appCtx
    ) {
        if (empty(self::$byId)) {
            $this->processResources();
        }
        $this->useApiVersioning(ApiVersioning::fromProperties(
            $this->ctxData->getPropertyContext(),
            self::declaredVersions(self::$byId)
        ));
        if ($this->apiVersioning !== null) {
            self::logInfo($this->apiVersioning->describe());
        }
    }

    /**
     * Sets the versioning config and checks the routes against it (boot
     * only): a `version` needs versioning on, and with the path strategy no
     * literal segment at the version index may look like a version.
     *
     * @throws InvalidSyntaxException WINTER-APIVER-0005
     */
    public function useApiVersioning(?ApiVersioning $versioning): void {
        foreach (self::$byId as $mapping) {
            if ($mapping->getApiVersion() === null) {
                // A version-neutral endpoint may be called without a version: its ApiVersion
                // parameter gets null, so a non-nullable one would fail every such call.
                foreach ($mapping->getInjectableParams() as $param) {
                    $type = $param->getType();
                    if ($type instanceof ReflectionNamedType && $type->getName() === ApiVersion::class && !$type->allowsNull()) {
                        throw ApiVersioning::invalid('Endpoint ' . $mapping->getId() . ' declares no API version, so its '
                            . 'parameter $' . $param->getName() . ' must be ?ApiVersion');
                    }
                }
            }
            if ($versioning === null && $mapping->getApiVersion() !== null) {
                throw ApiVersioning::invalid('Endpoint ' . $mapping->getId() . ' declares an API version but '
                    . 'winter.web.apiVersion is not configured');
            }
            if ($versioning !== null && $versioning->getStrategy() === ApiVersioning::PATH) {
                foreach ($mapping->getUriPaths() as $uriPath) {
                    $parts = $uriPath->getArray();
                    $part = $parts[$versioning->getIndex()] ?? null;
                    if ($part instanceof UriPathPart && !$part->isPathVariable()
                        && preg_match(ApiVersioning::PATH_SEGMENT_REGEX, $part->getPart()) === 1) {
                        throw ApiVersioning::invalid('Route "' . $uriPath->getNormalized() . '" of ' . $mapping->getId()
                            . ' has the version-shaped segment "' . $part->getPart() . '" at the API version path index');
                    }
                }
            }
        }
        $this->apiVersioning = $versioning;
        self::$cachedPaths = [];
    }

    public function getApiVersioning(): ?ApiVersioning {
        return $this->apiVersioning;
    }

    /**
     * Versions endpoints declare: each fixed version and baseline base.
     *
     * @param RequestMapping[] $mappings
     * @return ApiVersion[]
     */
    public static function declaredVersions(array $mappings): array {
        $out = [];
        foreach ($mappings as $mapping) {
            $req = $mapping->getApiVersion();
            if ($req !== null) {
                $out[(string)$req->version] = $req->version;
            }
        }
        return array_values($out);
    }

    private function processResources(): void {
        foreach ($this->ctxData->getResources() as $class) {

            /** @var ClassResource $class */
            if ($class->getAttribute(RestController::class) === null) {
                continue;
            }

            foreach ($class->getMethods() as $method) {
                /** @var MethodResource $method */
                $this->processMethodAttribute($class, $method);
            }
        }
    }

    /** @noinspection PhpUnusedParameterInspection */
    private function processMethodAttribute(
        ClassResource $class,
        MethodResource $method
    ): void {

        $attributes = $method->getAttributes();
        foreach ($attributes as $attribute) {
            if ($attribute instanceof RequestMapping) {
                $this->put($attribute);
            }
        }
    }

    public function put(RequestMapping $mapping) {
        if ($mapping->isRestController()) {
            return;
        }

        $id = $mapping->getId();
        if (isset(self::$byId[$id])) {
            // already scanned, so skip it
            return;
        }
        self::$byId[$id] = $mapping;
        try {
            $this->index($mapping);
        } catch (\Throwable $e) {
            // A refused route is not registered, so delete() never re-adds it.
            unset(self::$byId[$id]);
            throw $e;
        }
    }

    private function index(RequestMapping $mapping): void {
        // 2.4+: duplicates are per path, method and API version ("*" = version-neutral).
        $req = $mapping->getApiVersion();
        $vkey = $req?->key() ?? '*';
        foreach ($mapping->getUriPaths() as $uriPath) {
            $normalized = $uriPath->getNormalized();
            $regex = $uriPath->getRegex();
            $fullRegex = '/^' . $regex . '$/';

            foreach ($mapping->method as $httpMethod) {
                $method = $vkey === '*' ? $httpMethod : $httpMethod . '#' . $vkey;
                if (isset(self::$byUriMethod[$normalized][$method])) {
                    self::throwVersionedDuplicate($req, $normalized, $httpMethod, $mapping, self::$byUriMethod[$normalized][$method]);
                    throw new DuplicatePathException("Duplicate Path '$normalized' for '$method' detected at "
                        . ReflectionUtil::getFqName($mapping->getRefOwner())
                        . ', similar path already defined by '
                        . ReflectionUtil::getFqName(self::$byUriMethod[$normalized][$method]->getRefOwner())
                    );
                }

                if (isset(self::$byRegex[$fullRegex][$method])) {
                    self::throwVersionedDuplicate($req, $normalized, $httpMethod, $mapping, self::$byRegex[$fullRegex][$method]);
                    throw new DuplicatePathException("Duplicate Path '$normalized' detected at "
                        . ReflectionUtil::getFqName($mapping->getRefOwner())
                        . ', similar path already defined by '
                        . ReflectionUtil::getFqName(self::$byRegex[$fullRegex][$method]->getRefOwner())
                    );
                } else {
                    foreach (self::$byRegex as $otherRegex => $otherMappings) {
                        if (isset($otherMappings[$method])) {
                            if (preg_match($otherRegex, $normalized)) {
                                self::throwVersionedDuplicate($req, $normalized, $httpMethod, $mapping, $otherMappings[$method]);
                                throw new DuplicatePathException("Duplicate Path '$normalized' detected at "
                                    . ReflectionUtil::getFqName($mapping->getRefOwner())
                                    . ', similar path already defined by '
                                    . ReflectionUtil::getFqName($otherMappings[$method]->getRefOwner())
                                );
                            }

                            $otherMapping = $otherMappings[$method];
                            foreach ($otherMapping->getUriPaths() as $uriPath2) {
                                $otherNormalized = $uriPath2->getNormalized();
                                if (preg_match($fullRegex, $otherNormalized)) {
                                    self::throwVersionedDuplicate($req, $normalized, $httpMethod, $mapping, $otherMappings[$method]);
                                    throw new DuplicatePathException("Duplicate Path '$normalized' "
                                        . 'detected at '
                                        . ReflectionUtil::getFqName($mapping->getRefOwner())
                                        . ', similar path already defined by '
                                        . ReflectionUtil::getFqName($otherMappings[$method]->getRefOwner())
                                    );
                                }
                            }
                        }
                    }
                }

                $shape = self::$versionShape[$normalized][$httpMethod] ?? null;
                if ($shape !== null && $shape[0] !== $fullRegex
                    && ($req !== null || $shape[1]->getApiVersion() !== null)) {
                    throw ApiVersioning::invalid('Route "' . $uriPath->getRaw() . '" [' . $httpMethod . '] of '
                        . $mapping->getId() . ' and the same route of ' . $shape[1]->getId()
                        . ' are versions of one path with different path variable names or types; use the same ones in every version');
                }
                self::$byRegex[$fullRegex][$method] = $mapping;
                self::$byUriMethod[$normalized][$method] = $mapping;
                self::$versionShape[$normalized][$httpMethod] ??= [$fullRegex, $mapping];
                self::logInfo('Route [' . $httpMethod . '] "' . $normalized . '" registered.'
                    . ($req !== null ? ' (version ' . $req . ')' : ''));
            }
            $this->addToFullTextIndex($uriPath, $mapping, $fullRegex);
        }
    }

    /** A duplicate of a versioned endpoint carries WINTER-APIVER-0006; neutral ones keep the old exception. */
    private static function throwVersionedDuplicate(
        ?ApiVersionRequirement $req,
        string $normalized,
        string $method,
        RequestMapping $mapping,
        RequestMapping $other
    ): void {
        if ($req === null) {
            return;
        }
        throw (new DuplicatePathException("Duplicate Path '$normalized' for '$method' version " . $req . ' detected at '
            . ReflectionUtil::getFqName($mapping->getRefOwner())
            . ', the same version is already defined by '
            . ReflectionUtil::getFqName($other->getRefOwner())
        ))->withWinterErrorCode(ApiVersionError::DUPLICATE_MAPPING);
    }

    private function addToFullTextIndex(
        UriPath $uriPath,
        RequestMapping $mapping,
        string $fullRegex
    ): void {
        foreach ($mapping->method as $method) {
            if (!isset(self::$fullTextIndex[$method])) {
                self::$fullTextIndex[$method] = [];
            }
            $hasParts = false;
            $ref = &self::$fullTextIndex[$method];

            //echo "FullRegex: $fullRegex \n";
            foreach ($uriPath->getArray() as $pathPart) {
                /** @var $pathPart UriPathPart */
                if ($pathPart->isPathVariable()) {
                    $part = '/^' . $pathPart->getRegex() . '$/';
                } else {
                    $part = $pathPart->getPart();
                }

                if (!isset($ref[$part])) {
                    $ref[$part] = [];
                }
                $ref = &$ref[$part];
                $hasParts = true;
            }

            if (!$hasParts) {
                if (!isset($ref[''])) {
                    $ref[''] = [];
                }
                $ref = &$ref[''];
            }
            // '<mapping>' stays the first mapping of the leaf, so find() is
            // unchanged; '<variants>' holds every one by version key (2.4+).
            if (!isset($ref['<mapping>'])) {
                $ref['<mapping>'] = [$mapping, $fullRegex];
            }
            $req = $mapping->getApiVersion();
            $ref['<variants>'][$req?->key() ?? '*'] = [$mapping, $fullRegex, $req];
            unset($ref);
        }
    }

    public function find(string $path, string $method): ?MatchedRequestMapping {
        self::logDebug("Finding route for '$path', '$method' ");
        $path = trim($path, '/');
        $method = strtoupper($method);

        if (isset(self::$cachedPaths[$path][$method])) {
            $m = self::$cachedPaths[$path][$method];
            return new MatchedRequestMapping($m['obj'], $m['matches']);
        }

        if (!isset(self::$fullTextIndex[$method])) {
            return null;
        }

        $path = preg_replace('/\/+/', '/', $path);
        $pathParts = explode('/', $path);

        $matches = [];
        $node = self::matchParts(self::$fullTextIndex[$method], $pathParts, 0, $matches);
        if ($node === null || !isset($node['<mapping>'])) {
            return null;
        }

        if (!isset(self::$cachedPaths[$path]) && count(self::$cachedPaths) >= self::MAX_CACHED_PATHS) {
            unset(self::$cachedPaths[array_key_first(self::$cachedPaths)]);
        }
        self::$cachedPaths[$path][$method] = [
            'obj' => $node['<mapping>'][0],
            'regex' => $node['<mapping>'][1],
            'matches' => $matches
        ];

        return new MatchedRequestMapping(self::$cachedPaths[$path][$method]['obj'], $matches);
    }

    /**
     * Depth-first segment match with backtracking. The first matching
     * placeholder branch is not always the right one: sibling
     * placeholders with different names (e.g. admin/tenant/{id} vs
     * admin/tenant/{tenant_id}/unit) compile to different trie keys, so
     * a greedy descent can strand at a node with no mapping while a
     * sibling branch would match. Literal segments keep priority; every
     * matching placeholder branch is tried until one consumes the whole
     * path at a node carrying a mapping.
     *
     * @return array|null trie node after consuming all parts, else null
     */
    private static function matchParts(array $index, array $parts, int $pos, array &$matches, ?\Closure $accept = null): ?array {
        if ($pos >= count($parts)) {
            return $index;
        }

        $part = $parts[$pos];
        if (isset($index[$part]) && is_array($index[$part])) {
            $hit = self::matchParts($index[$part], $parts, $pos + 1, $matches, $accept);
            if ($hit !== null && self::acceptsLeaf($hit, $accept)) {
                return $hit;
            }
        }

        foreach ($index as $regex => $others) {
            if (!is_array($others) || strlen($regex) === 0 || $regex[0] !== '/') {
                continue;
            }
            $newMatches = [];
            if (preg_match($regex, $part, $newMatches)) {
                $saved = $matches;
                $matches = array_merge($matches, $newMatches);
                $hit = self::matchParts($others, $parts, $pos + 1, $matches, $accept);
                if ($hit !== null && self::acceptsLeaf($hit, $accept)) {
                    return $hit;
                }
                $matches = $saved;
            }
        }

        return null;
    }

    private static function acceptsLeaf(array $node, ?\Closure $accept): bool {
        return isset($node['<mapping>']) && ($accept === null || $accept($node));
    }

    /** @return array<string, ?ApiVersionRequirement> version key => requirement */
    private static function requirementsOf(array $leaf): array {
        $out = [];
        foreach ($leaf['<variants>'] ?? [] as $key => $variant) {
            $out[$key] = $variant[2] ?? null;
        }
        return $out;
    }

    /**
     * Picks one of a leaf's variants for a version (2.4+, pure): a fixed
     * version equal to it, else the highest baseline at or below it, else
     * the version-neutral one ("*") unless $versionedOnly. With no version
     * only the neutral one matches.
     *
     * @param array<string, ?ApiVersionRequirement> $requirements version key => requirement (null = neutral)
     * @return string|null the chosen version key
     */
    public static function selectVariant(array $requirements, ?ApiVersion $version, bool $versionedOnly = false): ?string {
        if ($version !== null) {
            $best = null;
            $bestReq = null;
            foreach ($requirements as $key => $req) {
                if ($req === null || !$req->matches($version)) {
                    continue;
                }
                if (!$req->baseline) {
                    return (string)$key;
                }
                if ($bestReq === null || $req->version->compareTo($bestReq->version) > 0) {
                    $best = (string)$key;
                    $bestReq = $req;
                }
            }
            if ($best !== null) {
                return $best;
            }
            if ($versionedOnly) {
                return null;
            }
        }
        return array_key_exists('*', $requirements) ? '*' : null;
    }

    public function hasVersionedCandidate(string $path, string $method): bool {
        $method = strtoupper($method);
        $path = (string)preg_replace('/\/+/', '/', trim($path, '/'));
        $key = '?' . $method;
        if (isset(self::$cachedPaths[$path][$key])) {
            return true;
        }
        if (!isset(self::$fullTextIndex[$method])) {
            return false;
        }
        $matches = [];
        $node = self::matchParts(self::$fullTextIndex[$method], explode('/', $path), 0, $matches,
            fn(array $leaf) => array_filter(self::requirementsOf($leaf)) !== []);
        if ($node === null) {
            // Negative answers are not cached: unmatched paths cannot grow the cache.
            return false;
        }
        self::cachePut($path, $key, true);
        return true;
    }

    public function findVersioned(string $path, string $method, ?ApiVersion $version, bool $versionedOnly = false): VersionedMatch {
        $method = strtoupper($method);
        $path = (string)preg_replace('/\/+/', '/', trim($path, '/'));
        // Only supported versions reach here (the dispatcher rejects others first),
        // so the per-path keys are bounded by methods x supported versions.
        $key = $method . '#' . ($version !== null ? (string)$version : '-') . ($versionedOnly ? '!' : '');
        if (isset(self::$cachedPaths[$path][$key])) {
            $m = self::$cachedPaths[$path][$key];
            return new VersionedMatch(VersionedMatch::MATCH, new MatchedRequestMapping($m['obj'], $m['matches']));
        }
        if (!isset(self::$fullTextIndex[$method])) {
            return new VersionedMatch(VersionedMatch::NO_PATH);
        }
        $parts = explode('/', $path);
        $matches = [];
        $chosen = null;
        $node = self::matchParts(self::$fullTextIndex[$method], $parts, 0, $matches,
            function (array $leaf) use ($version, $versionedOnly, &$chosen): bool {
                $chosen = self::selectVariant(self::requirementsOf($leaf), $version, $versionedOnly);
                return $chosen !== null;
            });
        if ($node !== null && $chosen !== null) {
            $mapping = $node['<variants>'][$chosen][0];
            self::cachePut($path, $key, ['obj' => $mapping, 'matches' => $matches]);
            return new VersionedMatch(VersionedMatch::MATCH, new MatchedRequestMapping($mapping, $matches));
        }
        $matches = [];
        if (self::matchParts(self::$fullTextIndex[$method], $parts, 0, $matches) === null) {
            return new VersionedMatch(VersionedMatch::NO_PATH);
        }
        return new VersionedMatch($version === null ? VersionedMatch::MISSING_VERSION : VersionedMatch::NOT_ACCEPTABLE);
    }

    public function findMappingById(string $path, string $method, string $mappingId): ?MatchedRequestMapping {
        $method = strtoupper($method);
        if (!isset(self::$fullTextIndex[$method])) {
            return null;
        }
        $path = (string)preg_replace('/\/+/', '/', trim($path, '/'));
        $matches = [];
        $found = null;
        self::matchParts(self::$fullTextIndex[$method], explode('/', $path), 0, $matches,
            function (array $leaf) use ($mappingId, &$found): bool {
                foreach ($leaf['<variants>'] ?? [] as $variant) {
                    if ($variant[0]->getId() === $mappingId) {
                        $found = $variant[0];
                        return true;
                    }
                }
                return false;
            });
        return $found !== null ? new MatchedRequestMapping($found, $matches) : null;
    }

    private static function cachePut(string $path, string $key, mixed $value): void {
        if (!isset(self::$cachedPaths[$path]) && count(self::$cachedPaths) >= self::MAX_CACHED_PATHS) {
            unset(self::$cachedPaths[array_key_first(self::$cachedPaths)]);
        }
        self::$cachedPaths[$path][$key] = $value;
    }

    /**
     * The methods mapped for a path, sorted and uppercase (2.4+, for the
     * 405 Allow header with `winter.web.strictStatusCodes`). HEAD and
     * OPTIONS appear only when mapped. Runs only on a miss; never writes
     * the path cache, so unmatched paths cannot grow it.
     *
     * @return string[]
     */
    public function allowedMethods(string $path, ?ApiVersion $version = null): array {
        // 2.4+: with versioning on, a method counts only if one of its mappings
        // accepts the request's version (or is version-neutral).
        $accept = $this->apiVersioning === null ? null
            : fn(array $leaf) => self::selectVariant(self::requirementsOf($leaf), $version) !== null;
        return self::allowedMethodsIn(self::$fullTextIndex, $path, $accept);
    }

    /**
     * allowedMethods() over a given route trie (method => trie), pure.
     *
     * @return string[]
     */
    public static function allowedMethodsIn(array $fullTextIndex, string $path, ?\Closure $accept = null): array {
        $path = (string)preg_replace('/\/+/', '/', trim($path, '/'));
        $parts = explode('/', $path);
        $allowed = [];
        foreach ($fullTextIndex as $method => $index) {
            $matches = [];
            $node = self::matchParts($index, $parts, 0, $matches, $accept);
            if ($node !== null && self::acceptsLeaf($node, $accept)) {
                $allowed[] = strtoupper((string)$method);
            }
        }
        $allowed = array_values(array_unique($allowed));
        sort($allowed);
        return $allowed;
    }

    /**
     * Remove every route whose declared path equals $path (as declared,
     * e.g. "users/{id}") or, failing that, whose pattern matches it.
     */
    public function delete(string $path): void {
        $path = trim($path, '/');
        // Declared templates compare in raw form: "users/{id}" -> "users/id".
        $declared = (string)preg_replace('/\{([^}:]+)(:[^}]*)?\}/', '$1', $path);
        $targets = [];
        $matched = [];
        foreach (self::$byId as $id => $mapping) {
            foreach ($mapping->getUriPaths() as $uriPath) {
                $normalized = trim($uriPath->getNormalized(), '/');
                if ($normalized === $path || trim($uriPath->getRaw(), '/') === $declared) {
                    $targets[$id] = $mapping;
                } elseif (preg_match('/^' . $uriPath->getRegex() . '$/', $path)) {
                    $matched[$id] = $mapping;
                }
            }
        }
        // Pattern matches are only a fallback: deleting the concrete
        // "users/me" must not also drop the "users/{id}" template route.
        if (empty($targets)) {
            $targets = $matched;
        }
        if (empty($targets)) {
            return;
        }
        foreach ($targets as $id => $mapping) {
            unset(self::$byId[$id]);
        }
        // Rebuild the indexes from the remaining mappings.
        $remaining = self::$byId;
        self::$byId = [];
        self::$byUriMethod = [];
        self::$byRegex = [];
        self::$fullTextIndex = [];
        self::$cachedPaths = [];
        self::$versionShape = [];
        foreach ($remaining as $mapping) {
            $this->put($mapping);
        }
    }

    public function getAll(): array {
        return self::$byId;
    }


}