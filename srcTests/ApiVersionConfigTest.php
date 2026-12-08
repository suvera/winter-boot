<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\web\route\WinterRequestMappingRegistry;
use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\DuplicatePathException;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\test\error\ErrorCodeAssert;
use dev\winterframework\web\version\ApiVersion;
use dev\winterframework\web\version\ApiVersionDeprecation;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\version\ApiVersionRequirement;
use dev\winterframework\web\version\InvalidApiVersionException;
use dev\winterframework\web\version\MissingApiVersionException;
use dev\winterframework\web\version\NotAcceptableApiVersionException;
use dev\winterframework\web\version\SemanticApiVersionParser;
use dev\winterframework\web\version\UnsupportedApiVersionException;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

#[RestController]
#[RequestMapping(path: '/avc', version: '2+')]
class AvConfigController {
    #[GetMapping(path: '/inherits')]
    public function inherits(): void {
    }

    #[GetMapping(path: '/own', version: '3.1')]
    public function own(): void {
    }

    #[GetMapping(path: '/bad', version: '1.x')]
    public function bad(): void {
    }
}

#[RestController]
class AvLiteralController {
    #[GetMapping(path: '/v1/avc-literal')]
    public function literal(): void {
    }
}

#[RestController]
class AvDupController {
    #[GetMapping(path: '/avc-dup/{id}', version: '1.0')]
    public function a(#[PathVariable] int $id): void {
    }

    #[GetMapping(path: '/avc-dup/{other}', version: '1')]
    public function b(#[PathVariable] int $other): void {
    }
}

#[RestController]
class AvParamController {
    #[GetMapping(path: '/avc-param/neutral')]
    public function neutral(ApiVersion $version): void {
    }

    #[GetMapping(path: '/avc-param/nullable')]
    public function nullable(?ApiVersion $version): void {
    }

    #[GetMapping(path: '/avc-param/fixed', version: '2')]
    public function fixed(ApiVersion $version): void {
    }
}

/** Doc 10: version syntax, `winter.web.apiVersion.*`, boot checks and APIVER codes. */
final class ApiVersionConfigTest extends TestCase {

    private static function props(array $values): McpTestProps {
        return new McpTestProps($values);
    }

    private static function codeOf(callable $fn): string {
        try {
            $fn();
        } catch (\Throwable $e) {
            return ErrorCodes::codeOf($e);
        }
        throw new AssertionFailed('expected an exception');
    }

    private static function mapping(string $class, string $method): RequestMapping {
        $ref = RefMethod::getInstance(new \ReflectionMethod($class, $method));
        $m = $ref->getAttributes(GetMapping::class)[0]->newInstance();
        $m->init($ref);
        return $m;
    }

    public function testParsesMajorMinorPatchWithOptionalV(): void {
        $this->assertSame('1.2.3', (string)SemanticApiVersionParser::parse('1.2.3'));
        $this->assertSame('2.0.0', (string)SemanticApiVersionParser::parse('v2'));
        $this->assertSame('1.1.0', (string)SemanticApiVersionParser::parse('V1.1'));
        $this->assertTrue(SemanticApiVersionParser::parse('2')->equals(new ApiVersion(2, 0, 0)));
    }

    public function testRejectsOverlongBadCharsetAndFourParts(): void {
        foreach (['', 'abc', '1.2.3.4', '1..2', '1.', 'v', 'vv1', '1234567', '1 ', "1\r\n", '-1', str_repeat('1', 40), 'latest'] as $bad) {
            $this->assertNull(SemanticApiVersionParser::tryParse($bad), json_encode($bad));
        }
        $this->assertThrows(InvalidApiVersionException::class, fn() => SemanticApiVersionParser::parse('x'));
    }

    public function testCompareToAndRequirements(): void {
        $p = fn($s) => SemanticApiVersionParser::parse($s);
        $this->assertSame(-1, $p('1.9')->compareTo($p('1.10')));
        $this->assertSame(1, $p('2')->compareTo($p('1.99.99')));
        $fixed = SemanticApiVersionParser::tryParseRequirement('1.2');
        $base = SemanticApiVersionParser::tryParseRequirement('1.2+');
        $this->assertFalse($fixed->baseline);
        $this->assertTrue($base->baseline);
        $this->assertTrue($fixed->matches($p('1.2.0')));
        $this->assertFalse($fixed->matches($p('1.3')));
        $this->assertTrue($base->matches($p('5')));
        $this->assertFalse($base->matches($p('1.1.9')));
        $this->assertSame('=1.2.0', $fixed->key());
        $this->assertSame('>=1.2.0', $base->key());
        $this->assertNull(SemanticApiVersionParser::tryParseRequirement('1.2++'));
    }

    public function testOffWhenNotConfigured(): void {
        $this->assertNull(ApiVersioning::fromProperties(self::props(['server.port' => 1])));
        $this->assertFalse(ApiVersioning::isConfigured(self::props(['winter.web.cors.allowedOrigins' => ['x']])));
    }

    public function testExactlyOneStrategyAndCutKeysFailBoot(): void {
        foreach ([
            ['winter.web.apiVersion.use.header' => 'A', 'winter.web.apiVersion.use.query' => 'v'],
            ['winter.web.apiVersion.supportedVersions' => ['1']],
            ['winter.web.apiVersion.use.mediaType.type' => 'application/json'],
            ['winter.web.apiVersion.use.header' => 'A', 'winter.web.apiVersion.parser' => 'X'],
            ['winter.web.apiVersion.use.header' => 'A', 'winter.web.apiVersion.supportedVersionsHeader' => 'X'],
            ['winter.web.apiVersion.use.header' => "A\r\nB"],
            ['winter.web.apiVersion.use.path' => 'x'],
            ['winter.web.apiVersion.use.header' => 'A', 'winter.web.apiVersion.supportedVersions' => ['1.x']],
            ['winter.web.apiVersion.use.header' => 'A', 'winter.web.apiVersion.defaultVersion' => '3'],
            ['winter.web.apiVersion.use.header' => 'A', 'winter.web.apiVersion.vary' => 'yes'],
            ['winter.web.apiVersion.use.header' => 'A', 'winter.web.apiVersion.supportedVersions' => [1.10]],
        ] as $i => $values) {
            $this->assertSame('WINTER-APIVER-0005', self::codeOf(fn() => ApiVersioning::fromProperties(self::props($values))), (string)$i);
        }
        try {
            ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.mediaType.type' => 'x']));
        } catch (InvalidSyntaxException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'not available in this release'), $e->getMessage());
        }
    }

    public function testStrategiesAndDetectSupportedVersions(): void {
        $v = ApiVersioning::fromProperties(self::props([
            'winter.web.apiVersion.use.query' => 'version',
            'winter.web.apiVersion.supportedVersions' => ['1.1', '1.0'],
            'winter.web.apiVersion.defaultVersion' => '1',
        ]), [new ApiVersion(2)]);
        $this->assertSame(ApiVersioning::QUERY, $v->getStrategy());
        $this->assertSame('version', $v->getName());
        $this->assertSame(['1.0.0', '1.1.0', '2.0.0'], $v->getSupportedStrings());
        $this->assertSame('1.0.0', (string)$v->getDefaultVersion());
        $this->assertNull($v->varyHeader(), 'no Vary for the query strategy');

        $off = ApiVersioning::fromProperties(self::props([
            'winter.web.apiVersion.use.path' => 1,
            'winter.web.apiVersion.supportedVersions' => ['1'],
            'winter.web.apiVersion.detectSupportedVersions' => false,
        ]), [new ApiVersion(2)]);
        $this->assertSame(['1.0.0'], $off->getSupportedStrings());
        $this->assertSame(1, $off->getIndex());

        $h = ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.header' => 'API-Version']));
        $this->assertSame('API-Version', $h->varyHeader());
    }

    public function testDeprecationDatesParsedAndBadLinkRejected(): void {
        $v = ApiVersioning::fromProperties(self::props([
            'winter.web.apiVersion.use.header' => 'API-Version',
            'winter.web.apiVersion.supportedVersions' => ['1.0'],
            'winter.web.apiVersion.deprecations' => [[
                'version' => '1.0',
                'deprecated' => '2026-06-30T00:00:00Z',
                'sunset' => '2027-01-31',
                'link' => 'https://developer.example.com/migrate',
            ]],
        ]));
        $d = $v->getDeprecation(new ApiVersion(1));
        $this->assertTrue($d instanceof ApiVersionDeprecation);
        $this->assertSame([
            'Deprecation' => '@1782777600',
            'Sunset' => 'Sun, 31 Jan 2027 00:00:00 GMT',
            'Link' => '<https://developer.example.com/migrate>; rel="deprecation"; type="text/html"',
        ], $d->headers());
        $this->assertNull($v->getDeprecation(new ApiVersion(2)));

        foreach ([
            ['version' => '1', 'link' => 'javascript:alert(1)'],
            ['version' => '1', 'link' => "https://x\r\nSet-Cookie: a"],
            ['version' => '1', 'sunset' => 'next tuesday'],
            ['version' => 'one'],
            ['version' => '1', 'extra' => 1],
        ] as $i => $entry) {
            $this->assertSame('WINTER-APIVER-0005', self::codeOf(fn() => ApiVersioning::fromProperties(self::props([
                'winter.web.apiVersion.use.header' => 'A',
                'winter.web.apiVersion.deprecations' => [$entry],
            ]))), (string)$i);
        }
    }

    public function testClassLevelVersionIsTheDefaultAndMethodReplacesIt(): void {
        $this->assertSame('2.0.0+', (string)self::mapping(AvConfigController::class, 'inherits')->getApiVersion());
        $this->assertSame('3.1.0', (string)self::mapping(AvConfigController::class, 'own')->getApiVersion());
        $code = self::codeOf(fn() => self::mapping(AvConfigController::class, 'bad'));
        $this->assertSame('WINTER-APIVER-0005', $code);
        $this->assertNull(self::mapping(AvLiteralController::class, 'literal')->getApiVersion());
    }

    public function testMappingVersionWithoutConfigAndLiteralVersionSegmentFailBoot(): void {
        $reg = (new \ReflectionClass(WinterRequestMappingRegistry::class))->newInstanceWithoutConstructor();
        $byId = new \ReflectionProperty(WinterRequestMappingRegistry::class, 'byId');
        $statics = [];
        foreach ((new \ReflectionClass(WinterRequestMappingRegistry::class))->getProperties(\ReflectionProperty::IS_STATIC) as $prop) {
            $statics[] = [$prop, $prop->getValue()];
        }
        try {
            $byId->setValue(null, []);
            $reg->put(self::mapping(AvConfigController::class, 'own'));
            $this->assertSame('WINTER-APIVER-0005', self::codeOf(fn() => $reg->useApiVersioning(null)));

            $byId->setValue(null, []);
            $reg->put(self::mapping(AvLiteralController::class, 'literal'));
            $path = ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.path' => 0]));
            $this->assertSame('WINTER-APIVER-0005', self::codeOf(fn() => $reg->useApiVersioning($path)));
            // Index 1 is "avc-literal": fine. The header strategy never checks segments.
            $reg->useApiVersioning(ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.path' => 1])));
            $reg->useApiVersioning(ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.header' => 'A'])));
        } finally {
            foreach ($statics as [$prop, $value]) {
                $prop->setValue(null, $value);
            }
        }
    }

    public function testNonNullableVersionParameterOnANeutralEndpointFailsBoot(): void {
        $reg = (new \ReflectionClass(WinterRequestMappingRegistry::class))->newInstanceWithoutConstructor();
        $byId = new \ReflectionProperty(WinterRequestMappingRegistry::class, 'byId');
        $statics = [];
        foreach ((new \ReflectionClass(WinterRequestMappingRegistry::class))->getProperties(\ReflectionProperty::IS_STATIC) as $prop) {
            $statics[] = [$prop, $prop->getValue()];
        }
        $header = ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.header' => 'A']));
        try {
            // A neutral endpoint may be called without a version: the parameter would get null.
            $byId->setValue(null, []);
            $reg->put(self::mapping(AvParamController::class, 'neutral'));
            foreach ([null, $header] as $versioning) {
                try {
                    $reg->useApiVersioning($versioning);
                    throw new AssertionFailed('accepted');
                } catch (\dev\winterframework\exception\InvalidSyntaxException $e) {
                    $this->assertSame('WINTER-APIVER-0005', ErrorCodes::codeOf($e));
                    $this->assertTrue(str_contains($e->getMessage(), '?ApiVersion'), $e->getMessage());
                }
            }
            $byId->setValue(null, []);
            $reg->put(self::mapping(AvParamController::class, 'nullable'));
            $reg->put(self::mapping(AvParamController::class, 'fixed'));
            $reg->useApiVersioning($header);
        } finally {
            foreach ($statics as [$prop, $value]) {
                $prop->setValue(null, $value);
            }
        }
    }

    public function testErrorCodes(): void {
        ErrorCodeAssert::assertCatalog([ApiVersionError::class], ['APIVER']);
        $this->assertSame('WINTER-APIVER-0001', ErrorCodes::codeOf(new InvalidApiVersionException()));
        $this->assertSame('WINTER-APIVER-0002', ErrorCodes::codeOf(new MissingApiVersionException()));
        $this->assertSame('WINTER-APIVER-0003', ErrorCodes::codeOf(new UnsupportedApiVersionException(['1.0.0'])));
        $this->assertSame('WINTER-APIVER-0004', ErrorCodes::codeOf(new NotAcceptableApiVersionException(['1.0.0'])));
        $this->assertSame(400, (new MissingApiVersionException())->getStatus()->getValue());

        $reg = (new \ReflectionClass(WinterRequestMappingRegistry::class))->newInstanceWithoutConstructor();
        $reg->put(self::mapping(AvDupController::class, 'a'));
        $dup = null;
        try {
            $reg->put(self::mapping(AvDupController::class, 'b'));
        } catch (DuplicatePathException $e) {
            $dup = $e;
        }
        $code = ErrorCodes::codeOf($dup);
        $this->assertSame('WINTER-APIVER-0006', $code);
        $reg->delete('avc-dup/{id}');
    }

    public function testBootWarnings(): void {
        $header = ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.header' => 'API-Version']));
        $cors = ['winter.web.cors.allowedOrigins' => ['https://a.example'], 'winter.web.cors.allowedHeaders' => ['Content-Type']];
        $w = \dev\winterframework\core\context\WinterWebContext::apiVersioningWarnings($header, self::props($cors), true);
        $this->assertSame(1, count($w));
        $this->assertTrue(str_contains($w[0], 'winter.web.cors.allowedHeaders'));
        $cors['winter.web.cors.allowedHeaders'][] = 'api-version';
        $this->assertSame([], \dev\winterframework\core\context\WinterWebContext::apiVersioningWarnings($header, self::props($cors), true));
        $path = ApiVersioning::fromProperties(self::props(['winter.web.apiVersion.use.path' => 0]));
        $this->assertSame([], \dev\winterframework\core\context\WinterWebContext::apiVersioningWarnings($path, self::props([]), false));
        $w = \dev\winterframework\core\context\WinterWebContext::apiVersioningWarnings($path, self::props([]), true);
        $this->assertTrue(str_contains($w[0], 'winter.web.routingPath'));
    }

    public function testRequirementOfAMapping(): void {
        $r = new ApiVersionRequirement(new ApiVersion(1, 2), true);
        $this->assertSame('1.2.0+', (string)$r);
    }
}
