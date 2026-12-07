<?php
declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/McpInvokerTest.php';
require_once __DIR__ . '/OpenApiDocumentTest.php';

use dev\winterframework\openapi\OpenApiConfig;
use dev\winterframework\openapi\OpenApiController;
use dev\winterframework\openapi\OpenApiDocumentBuilder;
use dev\winterframework\openapi\OpenApiSupport;
use dev\winterframework\openapi\DefaultErrorResponseSchemaProvider;
use dev\winterframework\openapi\ProblemDetailErrorResponseSchemaProvider;
use dev\winterframework\schema\SchemaValidator;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\version\SemanticApiVersionParser;
use Symfony\Component\Yaml\Yaml;
use winterBootTests\Fixtures\OpenApi\OrderApiController;
use winterBootTests\Fixtures\OpenApi\VersionedApiController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

class OpenApiControllerTest extends TestCase {

    /** A dispatcher serving the fixture controller and its OpenAPI documents. */
    private static function harness(array $props = [], ?ApiVersioning $versioning = null, string $controller = OrderApiController::class): DispatcherHarness {
        $config = OpenApiConfig::fromProperties(new McpTestProps(['winter.openapi.enabled' => true] + $props));
        $routes = OpenApiSupport::routes($config, $versioning);
        $openApi = new OpenApiController($routes);
        $registry = new McpTestMappings();
        $h = new DispatcherHarness([$controller], [], [], null, null, [OpenApiController::class => $openApi], registry: $registry);
        foreach (OpenApiSupport::routeMappings($config, $routes) as $m) {
            $registry->put($m);
        }
        $builder = new OpenApiDocumentBuilder($config, 'shop', '1.0.0', '/', new DefaultErrorResponseSchemaProvider(),
            versioning: $versioning);
        $openApi->setDocuments($builder->buildAll($registry->getAll()));
        return $h;
    }

    public function testJsonYamlEtag304(): void {
        $h = self::harness();
        [$status, $doc, $res, $raw] = $h->call('GET', '/openapi.json');
        $this->assertSame(200, $status);
        $this->assertSame('3.1.0', $doc['openapi']);
        $this->assertTrue(isset($doc['paths']['/orders/{id}']));
        $this->assertFalse(isset($doc['paths']['/openapi.json']), 'the document routes are never documented');
        $this->assertSame('application/json', $res->getHeaders()->getFirst('Content-Type'));
        $this->assertSame('no-cache', $res->getHeaders()->getFirst('Cache-Control'));
        $this->assertSame('nosniff', $res->getHeaders()->getFirst('X-Content-Type-Options'));
        $this->assertFalse(str_contains($raw, "\n"), 'compact by default');
        $etag = $res->getHeaders()->getFirst('ETag');
        $this->assertSame(1, preg_match('/^"[0-9a-f]{32}"$/', (string)$etag));

        [$status, , , $pretty] = $h->call('GET', '/openapi.json', ['pretty' => '']);
        $this->assertSame(200, $status);
        $this->assertTrue(str_contains($pretty, "\n    \"info\""));
        $this->assertSame(json_decode($raw, true), json_decode($pretty, true));

        [$status, , $res, $yaml] = $h->call('GET', '/openapi.yaml');
        $this->assertSame(200, $status);
        $this->assertSame('application/yaml', $res->getHeaders()->getFirst('Content-Type'));
        $this->assertSame(json_decode($raw, true), json_decode(json_encode(Yaml::parse($yaml)), true));
        $this->assertTrue(str_contains($yaml, "\n        '200':\n"), 'status keys are quoted in YAML');

        [$status, , $res, $body] = $h->call('GET', '/openapi.json', [], null, ['If-None-Match' => 'W/"x", ' . $etag]);
        $this->assertSame(304, $status);
        $this->assertSame('', $body);
        $this->assertSame($etag, $res->getHeaders()->getFirst('ETag'));
        [$status] = $h->call('GET', '/openapi.json', [], null, ['If-None-Match' => '"other"']);
        $this->assertSame(200, $status);
    }

    public function testOtherMethodsAre405(): void {
        $h = self::harness();
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $m) {
            [$status, , $res] = $h->call($m, '/openapi.json');
            $this->assertSame(405, $status, $m);
            $this->assertSame('GET', $res->getHeaders()->getFirst('Allow'));
        }
    }

    public function testYamlOffAndCustomPath(): void {
        $h = self::harness(['winter.openapi.yaml' => false, 'winter.openapi.path' => '/docs/api']);
        [$status] = $h->call('GET', '/docs/api.json');
        $this->assertSame(200, $status);
        [$status] = $h->call('GET', '/docs/api.yaml');
        $this->assertSame(404, $status);
        [$status] = $h->call('GET', '/openapi.json');
        $this->assertSame(404, $status);
    }

    public function testVersionDocumentsServedByName(): void {
        $v = ApiVersioning::fromProperties(new McpTestProps(['winter.web.apiVersion.use.header' => 'API-Version',
            'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0']]), [SemanticApiVersionParser::parse('1.0')]);
        $h = self::harness([], $v, VersionedApiController::class);
        [, $main] = $h->call('GET', '/openapi.json');
        $this->assertSame('2', $main['info']['x-api-version'], 'highest version without a default');
        [$status, $v1] = $h->call('GET', '/openapi/v1.json');
        $this->assertSame(200, $status);
        $this->assertSame('versionedApiV1', $v1['paths']['/items/{id}']['get']['operationId']);
        [$status] = $h->call('GET', '/openapi/v1.yaml');
        $this->assertSame(200, $status);
        [$status, , , $raw] = $h->call('GET', '/openapi/v9.json');
        $this->assertSame(404, $status, 'names are fixed at boot');
        $this->assertFalse(str_contains($raw, 'v9'), 'the unknown name is not echoed');
        [$status, , $res] = $h->call('DELETE', '/openapi/v1.json');
        $this->assertSame(405, $status);
        $this->assertSame('GET', $res->getHeaders()->getFirst('Allow'));
    }

    public function testEveryRouteHasItsOwnHandler(): void {
        // WinterRequestMappingRegistry keys mappings by handler method: a shared one would drop routes.
        $v = ApiVersioning::fromProperties(new McpTestProps(['winter.web.apiVersion.use.query' => 'v',
            'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0']]));
        $config = new OpenApiConfig(true, '/docs/api');
        $ids = array_map(fn($m) => $m->getId(), OpenApiSupport::routeMappings($config, OpenApiSupport::routes($config, $v)));
        $this->assertSame(count($ids), count(array_unique($ids)), implode(', ', $ids));
        $this->assertSame(5, count($ids));
    }

    /**
     * The published error schemas describe the bodies the error controllers
     * really render: 404, 400 and a validation failure, in both formats.
     */
    public function testErrorSchemasValidateRealBodies(): void {
        foreach ([false, true] as $problem) {
            $controller = $problem ? new \dev\winterframework\core\web\error\ProblemDetailErrorController(
                new \dev\winterframework\core\web\format\DefaultResponseRenderer(), new ProblemDetailsConfig(true, '', true, true)) : null;
            $provider = $problem
                ? new ProblemDetailErrorResponseSchemaProvider(new ProblemDetailsConfig(true, '', true, true))
                : new DefaultErrorResponseSchemaProvider();
            $h = new DispatcherHarness([OrderApiController::class], [], [], $controller);
            $bodies = [
                $h->call('GET', '/no/such/route'),
                $h->call('GET', '/orders/5'),
                $h->call('POST', '/orders', [], ['customer' => '', 'qty' => 500]),
            ];
            $defs = json_decode(str_replace('#/components/schemas/', '#/$defs/', json_encode($provider->components())), true);
            foreach ($defs as &$def) {
                $def['additionalProperties'] = false; // no member the schema does not list
            }
            unset($def);
            foreach ($bodies as $i => [$status, $body]) {
                $this->assertTrue($status >= 400 && is_array($body), 'case ' . $i . ': ' . $status);
                $error = $provider->errorResponse($status);
                $schema = json_decode(str_replace('#/components/schemas/', '#/$defs/', json_encode($error['schema'])), true)
                    + ['$defs' => $defs];
                $this->assertNull(SchemaValidator::validate($body, $schema), ($problem ? 'problem' : 'legacy') . ' case ' . $i
                    . ': ' . json_encode($body));
            }
            $this->assertTrue(isset($bodies[2][1]['errors']), 'the validation case reaches the field list: ' . json_encode($bodies[2][1]));
        }
    }

    public function testDisabledRegistersNoRoute(): void {
        $ctx = new \dev\winterframework\core\context\ApplicationContextData();
        $ctx->setPropertyContext(new McpTestProps(['server.port' => 8080]));
        $registry = new McpTestMappings();
        $this->assertNull(OpenApiSupport::register($ctx, $registry));
        $this->assertSame([], $registry->getAll());
    }

    public function testRoutesPlan(): void {
        $config = new OpenApiConfig(true, '/openapi');
        $this->assertSame(['/openapi.json' => 'default', '/openapi.yaml' => 'default'], OpenApiSupport::routes($config, null));
        $this->assertTrue(OpenApiController::matchesEtag('*', '"a"'));
        $this->assertTrue(OpenApiController::matchesEtag(' "b" , W/"a"', '"a"'));
        $this->assertFalse(OpenApiController::matchesEtag(str_repeat('"a",', 600), '"a"'), 'oversized header ignored');
        $this->assertFalse(OpenApiController::matchesEtag(null, '"a"'));
    }
}
