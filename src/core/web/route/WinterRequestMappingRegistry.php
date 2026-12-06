<?php
declare(strict_types=1);

namespace dev\winterframework\core\web\route;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\web\MatchedRequestMapping;
use dev\winterframework\exception\DuplicatePathException;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\util\UriPath;
use dev\winterframework\stereotype\util\UriPathPart;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\util\log\Wlf4p;

final class WinterRequestMappingRegistry implements RequestMappingRegistry {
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

    public function __construct(
        private ApplicationContextData $ctxData,
        private ApplicationContext $appCtx
    ) {
        if (empty(self::$byId)) {
            $this->processResources();
        }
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

        foreach ($mapping->getUriPaths() as $uriPath) {
            $normalized = $uriPath->getNormalized();
            $regex = $uriPath->getRegex();
            $fullRegex = '/^' . $regex . '$/';

            foreach ($mapping->method as $method) {
                if (isset(self::$byUriMethod[$normalized][$method])) {
                    throw new DuplicatePathException("Duplicate Path '$normalized' for '$method' detected at "
                        . ReflectionUtil::getFqName($mapping->getRefOwner())
                        . ', similar path already defined by '
                        . ReflectionUtil::getFqName(self::$byUriMethod[$normalized][$method]->getRefOwner())
                    );
                }

                if (isset(self::$byRegex[$fullRegex][$method])) {
                    throw new DuplicatePathException("Duplicate Path '$normalized' detected at "
                        . ReflectionUtil::getFqName($mapping->getRefOwner())
                        . ', similar path already defined by '
                        . ReflectionUtil::getFqName(self::$byRegex[$fullRegex][$method]->getRefOwner())
                    );
                } else {
                    foreach (self::$byRegex as $otherRegex => $otherMappings) {
                        if (isset($otherMappings[$method])) {
                            if (preg_match($otherRegex, $normalized)) {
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

                self::$byRegex[$fullRegex][$method] = $mapping;
                self::$byUriMethod[$normalized][$method] = $mapping;
                self::logInfo('Route [' . $method . '] "' . $normalized . '" registered.');
            }
            $this->addToFullTextIndex($uriPath, $mapping, $fullRegex);
        }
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
                $ref[''] = [
                    '<mapping>' => [$mapping, $fullRegex]
                ];
            } else {
                $ref['<mapping>'] = [$mapping, $fullRegex];
            }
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
    private static function matchParts(array $index, array $parts, int $pos, array &$matches): ?array {
        if ($pos >= count($parts)) {
            return $index;
        }

        $part = $parts[$pos];
        if (isset($index[$part]) && is_array($index[$part])) {
            $hit = self::matchParts($index[$part], $parts, $pos + 1, $matches);
            if ($hit !== null && isset($hit['<mapping>'])) {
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
                $hit = self::matchParts($others, $parts, $pos + 1, $matches);
                if ($hit !== null && isset($hit['<mapping>'])) {
                    return $hit;
                }
                $matches = $saved;
            }
        }

        return null;
    }

    /**
     * The methods mapped for a path, sorted and uppercase (2.4+, for the
     * 405 Allow header with `winter.web.strictStatusCodes`). HEAD and
     * OPTIONS appear only when mapped. Runs only on a miss; never writes
     * the path cache, so unmatched paths cannot grow it.
     *
     * @return string[]
     */
    public function allowedMethods(string $path): array {
        return self::allowedMethodsIn(self::$fullTextIndex, $path);
    }

    /**
     * allowedMethods() over a given route trie (method => trie), pure.
     *
     * @return string[]
     */
    public static function allowedMethodsIn(array $fullTextIndex, string $path): array {
        $path = (string)preg_replace('/\/+/', '/', trim($path, '/'));
        $parts = explode('/', $path);
        $allowed = [];
        foreach ($fullTextIndex as $method => $index) {
            $matches = [];
            $node = self::matchParts($index, $parts, 0, $matches);
            if ($node !== null && isset($node['<mapping>'])) {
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
        foreach ($remaining as $mapping) {
            $this->put($mapping);
        }
    }

    public function getAll(): array {
        return self::$byId;
    }


}