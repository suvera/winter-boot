<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\core\web\route\VersionedMatch;
use dev\winterframework\core\web\route\WinterRequestMappingRegistry;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\web\version\ApiVersion;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\version\SemanticApiVersionParser;
use winterBootTests\Support\TestCase;

#[RestController]
class RvmController {
    #[GetMapping(path: '/rvm/orders/{id}', version: '1')]
    public function byId(#[PathVariable] int $id): void {
    }

    #[GetMapping(path: '/rvm/orders/{id}', version: '2+')]
    public function byIdV2(#[PathVariable] int $id): void {
    }

    #[GetMapping(path: '/rvm/orders/{orderId}/lines', version: '1+')]
    public function lines(#[PathVariable] int $orderId): void {
    }
}

#[RestController]
class RvmSplitController {
    #[GetMapping(path: '/rvm-split/{id}', version: '1+')]
    public function v1(#[PathVariable] int $id): void {
    }

    #[GetMapping(path: '/rvm-split/{orderId}', version: '2+')]
    public function v2(#[PathVariable] int $orderId): void {
    }

    #[GetMapping(path: '/rvm-split2/{id}')]
    public function neutral(#[PathVariable] int $id): void {
    }

    #[GetMapping(path: '/rvm-split2/{key}', version: '2')]
    public function keyed(#[PathVariable] string $key): void {
    }
}

/** Doc 10 §6.3: version selection on a route leaf, and across placeholder siblings. */
final class RouteVersionMatchTest extends TestCase {

    private static function req(string $s): ?\dev\winterframework\web\version\ApiVersionRequirement {
        return SemanticApiVersionParser::tryParseRequirement($s);
    }

    public function testSelectVariantRules(): void {
        $leaf = ['=1.2.0' => self::req('1.2'), '>=1.2.0' => self::req('1.2+'), '>=2.0.0' => self::req('2+'), '*' => null];
        $v = fn(string $s) => SemanticApiVersionParser::parse($s);
        $this->assertSame('=1.2.0', WinterRequestMappingRegistry::selectVariant($leaf, $v('1.2')), 'fixed beats baseline');
        $this->assertSame('>=1.2.0', WinterRequestMappingRegistry::selectVariant($leaf, $v('1.9')));
        $this->assertSame('>=2.0.0', WinterRequestMappingRegistry::selectVariant($leaf, $v('7')), 'highest baseline below');
        $this->assertSame('*', WinterRequestMappingRegistry::selectVariant($leaf, $v('1.0')), 'neutral fallback');
        $this->assertNull(WinterRequestMappingRegistry::selectVariant($leaf, $v('1.0'), true), 'not for a stripped path version');
        $this->assertSame('*', WinterRequestMappingRegistry::selectVariant($leaf, null), 'no version: neutral only');
        unset($leaf['*']);
        $this->assertNull(WinterRequestMappingRegistry::selectVariant($leaf, null));
    }

    public function testBacktrackingAcrossPlaceholderSiblingsWithVersions(): void {
        $reg = (new \ReflectionClass(WinterRequestMappingRegistry::class))->newInstanceWithoutConstructor();
        foreach (['byId', 'byIdV2', 'lines'] as $m) {
            $ref = RefMethod::getInstance(new \ReflectionMethod(RvmController::class, $m));
            $mapping = $ref->getAttributes(GetMapping::class)[0]->newInstance();
            $mapping->init($ref);
            $reg->put($mapping);
        }
        $reg->useApiVersioning(ApiVersioning::fromProperties(new McpTestProps(['winter.web.apiVersion.use.header' => 'V'])));
        try {
            $owner = function (string $path, string $v) use ($reg): string {
                $m = $reg->findVersioned($path, 'GET', new ApiVersion((int)$v));
                return $m->outcome === VersionedMatch::MATCH ? $m->match->getMapping()->getRefOwner()->getName() : 'outcome ' . $m->outcome;
            };
            $this->assertSame('byId', $owner('rvm/orders/5', '1'));
            $this->assertSame('byIdV2', $owner('rvm/orders/5', '3'));
            $this->assertSame('lines', $owner('rvm/orders/5/lines', '4'));
            $this->assertSame('outcome ' . VersionedMatch::NOT_ACCEPTABLE, $owner('rvm/orders/5/lines', '0'));
            $this->assertSame(VersionedMatch::MISSING_VERSION, $reg->findVersioned('rvm/orders/5', 'GET', null)->outcome);
            $this->assertSame(VersionedMatch::NO_PATH, $reg->findVersioned('rvm/nothing', 'GET', new ApiVersion(1))->outcome);
            $this->assertTrue($reg->hasVersionedCandidate('rvm/orders/5', 'GET'));
            $this->assertFalse($reg->hasVersionedCandidate('rvm/orders/5', 'POST'));
            // find() is unchanged: the leaf's first mapping, whatever its version.
            $this->assertSame('byId', $reg->find('rvm/orders/5', 'GET')->getMapping()->getRefOwner()->getName());
            $this->assertSame(['GET'], $reg->allowedMethods('rvm/orders/5', new ApiVersion(2)));
            $this->assertSame([], $reg->allowedMethods('rvm/orders/5/lines', new ApiVersion(0, 5)));
            $this->assertSame([], $reg->allowedMethods('rvm/orders/5', null), 'versioned-only path, no version');
        } finally {
            $reg->delete('rvm/orders/{id}');
            $reg->delete('rvm/orders/{orderId}/lines');
        }
    }

    /**
     * Versions of one path on different trie leaves would be chosen by
     * registration order (a v3 request could get the 1+ handler), so they
     * stop startup instead.
     */
    public function testVersionsOfOnePathMustShareVariableNamesAndTypes(): void {
        $reg = (new \ReflectionClass(WinterRequestMappingRegistry::class))->newInstanceWithoutConstructor();
        $put = function (string $m) use ($reg): void {
            $ref = RefMethod::getInstance(new \ReflectionMethod(RvmSplitController::class, $m));
            $mapping = $ref->getAttributes(GetMapping::class)[0]->newInstance();
            $mapping->init($ref);
            $reg->put($mapping);
        };
        foreach ([['v1', 'v2'], ['neutral', 'keyed']] as [$first, $second]) {
            $put($first);
            $code = null;
            try {
                $put($second);
            } catch (\Throwable $e) {
                $code = \dev\winterframework\exception\code\ErrorCodes::codeOf($e);
                $this->assertTrue(str_contains($e->getMessage(), 'different path variable names or types'), $e->getMessage());
            }
            $this->assertSame('WINTER-APIVER-0005', $code, $second);
        }
        $reg->delete('rvm-split/{id}');
        $reg->delete('rvm-split2/{id}');
    }
}
