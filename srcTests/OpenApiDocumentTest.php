<?php
declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/McpInvokerTest.php';
require_once __DIR__ . '/fixtures/mcp/Sub/ImportedDto.php';
require_once __DIR__ . '/fixtures/openapi/OpenApiFixtures.php';

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\openapi\DefaultErrorResponseSchemaProvider;
use dev\winterframework\openapi\OpenApiConfig;
use dev\winterframework\openapi\OpenApiDocumentBuilder;
use dev\winterframework\openapi\OperationContext;
use dev\winterframework\openapi\OperationCustomizer;
use dev\winterframework\openapi\ProblemDetailErrorResponseSchemaProvider;
use dev\winterframework\openapi\schema\ValidationSchemaContributor;
use dev\winterframework\schema\SchemaException;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\test\error\ErrorCodeAssert;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\version\SemanticApiVersionParser;
use winterBootTests\Fixtures\OpenApi\BadResponseController;
use winterBootTests\Fixtures\OpenApi\BearerSchemes;
use winterBootTests\Fixtures\OpenApi\ClashAController;
use winterBootTests\Fixtures\OpenApi\ClashBController;
use winterBootTests\Fixtures\OpenApi\DefaultSecuredController;
use winterBootTests\Fixtures\OpenApi\OrderApiController;
use winterBootTests\Fixtures\OpenApi\SecuredApiController;
use winterBootTests\Fixtures\OpenApi\VersionedApiController;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

class OpenApiDocumentTest extends TestCase {

    /** @return RequestMapping[] */
    public static function mappings(string ...$classes): array {
        $out = [];
        foreach ($classes as $cls) {
            foreach (DispatcherHarness::resource($cls)->getMethods() as $m) {
                foreach ($m->getAttributes() as $attr) {
                    if ($attr instanceof RequestMapping) {
                        $out[] = $attr;
                    }
                }
            }
        }
        return $out;
    }

    private static function builder(array $config = [], array $opts = []): OpenApiDocumentBuilder {
        return new OpenApiDocumentBuilder(
            OpenApiConfig::fromProperties(new McpTestProps(['winter.openapi.enabled' => true] + $config)),
            'shop',
            '1.2.3',
            $opts['contextPath'] ?? '/',
            array_key_exists('errors', $opts) ? $opts['errors'] : new DefaultErrorResponseSchemaProvider(),
            $opts['schemes'] ?? [],
            $opts['customizers'] ?? [],
            [],
            [new ValidationSchemaContributor()],
            $opts['strict'] ?? false,
            $opts['versioning'] ?? null,
            $opts['mcp'] ?? [],
        );
    }

    private static function doc(string ...$classes): array {
        return self::builder()->build(self::mappings(...$classes), 'default', null);
    }

    /** Round-trips through JSON, as clients see it. */
    private static function json(array $doc): array {
        return json_decode(json_encode($doc, JSON_UNESCAPED_SLASHES), true);
    }

    private static function codeOf(callable $fn): string {
        try {
            $fn();
        } catch (\Throwable $e) {
            return ErrorCodes::codeOf($e);
        }
        throw new AssertionFailed('expected an exception');
    }

    private static function versioning(array $props): ApiVersioning {
        return ApiVersioning::fromProperties(new McpTestProps($props), [
            SemanticApiVersionParser::parse('1.0'), SemanticApiVersionParser::parse('2.0'),
        ]);
    }

    public function testDocumentHeaderInfoServersAndTags(): void {
        $doc = self::json(self::builder([], ['contextPath' => '/shop'])->build(self::mappings(OrderApiController::class), 'default', null));
        $this->assertSame('3.1.0', $doc['openapi']);
        $this->assertSame(['title' => 'shop', 'version' => '1.2.3'], $doc['info']);
        $this->assertSame([['url' => '/shop']], $doc['servers']);
        $this->assertSame([['name' => 'orders', 'description' => 'Order operations']], $doc['tags']);
        $this->assertSame(['orders'], $doc['paths']['/orders/{id}']['get']['tags']);
    }

    public function testPathVariablesQueryHeaderCookieParameters(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $get = $doc['paths']['/orders/{id}']['get'];
        $this->assertSame('Get one order.', $get['summary']);
        $this->assertSame('Reads the order and its lines.', $get['description']);
        $byName = array_column($get['parameters'], null, 'name');
        $this->assertSame(['name' => 'id', 'in' => 'path', 'description' => 'the order id', 'required' => true,
            'schema' => ['type' => 'integer', 'minimum' => 0]], $byName['id']);
        $this->assertSame('query', $byName['limit']['in']);
        $this->assertSame(10, $byName['limit']['schema']['default']);
        $this->assertSame('page size', $byName['limit']['description']);
        $this->assertSame('header', $byName['authorization']['in']);
        $this->assertSame('cookie', $byName['session']['in']);
        $this->assertFalse($byName['session']['required']);
        $this->assertSame('Locale code', $byName['locale']['description']);
        $this->assertSame('en', $byName['locale']['example']);
    }

    public function testConstrainedParametersNeverLeakTheRequiredMarker(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $this->assertFalse(str_contains(json_encode($doc), 'winterRequired'));
        $byName = array_column($doc['paths']['/orders/code/{code}']['get']['parameters'], null, 'name');
        $code = $byName['code']['schema'];
        $this->assertSame(['string', 1, 8], [$code['type'], $code['minLength'], $code['maxLength']]);
        $this->assertSame([['pattern' => '^[a-zA-Z_0-9\-\.\:\;\$\=\+\&\%]+$'], ['pattern' => '\S']], $code['allOf'],
            'the route pattern is kept next to the constraint pattern');
        $this->assertTrue($byName['q']['required'], '#[NotNull] makes an optional parameter required');
        $this->assertSame('string', $byName['q']['schema']['type'], 'and removes null');
    }

    public function testSensitiveHeaderDefaultsNeverEmitted(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $byName = array_column($doc['paths']['/orders/{id}']['get']['parameters'], null, 'name');
        $this->assertFalse(isset($byName['authorization']['schema']['default']), 'secret-like name');
        $this->assertFalse(isset($byName['pin']['schema']['default']), '#[SensitiveParameter]');
        $this->assertSame('password', $byName['pin']['schema']['format']);
        $this->assertFalse(str_contains(json_encode($doc), 'Bearer default'));
        $this->assertFalse(str_contains(json_encode($doc), '1234'));
    }

    public function testRequestBodyMediaTypesFollowConsumesElseParserTypes(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $body = $doc['paths']['/orders']['post']['requestBody'];
        $this->assertTrue($body['required']);
        $this->assertSame(['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data', 'application/xml'],
            array_keys($body['content']));
        $this->assertSame('#/components/schemas/CreateOrderBody', $body['content']['application/json']['schema']['$ref']);
        $text = $doc['paths']['/orders/text/{id}']['put']['requestBody'];
        $this->assertSame(['text/plain' => ['schema' => ['type' => 'string']]], $text['content']);
        $form = $doc['paths']['/orders/form']['post']['requestBody'];
        $schema = $form['content']['application/x-www-form-urlencoded']['schema'];
        $this->assertSame(['age', 'name'], array_keys($schema['properties']));
        $this->assertSame(['name'], $schema['required']);
    }

    public function testValidationConstraintsBecomeKeywords(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $c = $doc['components']['schemas']['CreateOrderBody'];
        $this->assertSame(['type' => 'string', 'description' => 'Who orders.', 'minLength' => 1, 'maxLength' => 40,
            'pattern' => '\S'], $c['properties']['customer']);
        $this->assertSame(1, $c['properties']['qty']['minimum']);
        $this->assertSame(99, $c['properties']['qty']['maximum']);
        $this->assertSame('email', $c['properties']['email']['format']);
        $this->assertSame(254, $c['properties']['email']['maxLength']);
        $this->assertSame('^(?:^[A-Z]{3}\d+$)$', $c['properties']['promo_code']['pattern']);
        $this->assertFalse(isset($c['properties']['lookbehind']['pattern']), 'lookbehind is not ECMA-262');
        $this->assertSame(['customer'], $c['required']);
    }

    public function testOperationIdDerivedUniqueAndClashIsBootError(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $this->assertSame('orderApiGet', $doc['paths']['/orders/{id}']['get']['operationId']);
        $this->assertSame('orderApiTwoPaths', $doc['paths']['/orders/a/{id}']['put']['operationId']);
        $this->assertSame('orderApiTwoPaths_put', $doc['paths']['/orders/b/{id}']['put']['operationId']);
        $snake = self::json(self::builder(['winter.openapi.operationIdStyle' => 'snake'])
            ->build(self::mappings(OrderApiController::class), 'default', null));
        $this->assertSame('order_api_get', $snake['paths']['/orders/{id}']['get']['operationId']);
        $this->assertSame('WINTER-OPENAPI-0003', self::codeOf(fn() => self::doc(ClashAController::class, ClashBController::class)));
    }

    public function testMultiPathAndAllMethodsMapping(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $this->assertSame(['get', 'put', 'post', 'delete', 'patch'], array_keys($doc['paths']['/orders/any']));
        $this->assertTrue(isset($doc['paths']['/orders/a/{id}']['put']) && isset($doc['paths']['/orders/b/{id}']['put']));
        $this->assertFalse(isset($doc['paths']['/orders/hidden']));
    }

    public function testResponseSchemasFromReturnTypesAndApiResponse(): void {
        $builder = self::builder();
        $doc = self::json($builder->build(self::mappings(OrderApiController::class), 'default', null));
        $list = $doc['paths']['/orders']['get']['responses']['200'];
        $this->assertSame('the orders', $list['description']);
        $items = $list['content']['application/json']['schema']['items'];
        $this->assertSame(['id', 'total'], array_keys($items['properties']));
        $this->assertSame(['description' => 'OK'], $doc['paths']['/orders/{id}']['delete']['responses']['200']);
        $this->assertSame(['type' => 'string'], $doc['paths']['/orders/any']['get']['responses']['200']['content']['text/plain']['schema']);
        $created = $doc['paths']['/orders']['post']['responses']['201'];
        $this->assertSame('Created', $created['description']);
        $this->assertSame('The new order', $created['headers']['Location']['description']);
        $this->assertFalse(isset($doc['paths']['/orders']['post']['responses']['200']), 'an explicit 2xx replaces the derived 200');
        $raw = $doc['paths']['/orders/raw']['get']['responses']['200'];
        $this->assertSame([], $raw['content']['application/json']['schema']);
        $this->assertSame('{}', json_encode($builder->build(self::mappings(OrderApiController::class), 'default', null)
            ['paths']['/orders/raw']['get']['responses']['200']['content']['application/json']['schema']));
        $messages = array_map(fn($m) => $m[0] . ':' . $m[1], $builder->getMessages());
        $this->assertTrue((bool)array_filter($messages, fn($m) => str_starts_with($m, 'warning:') && str_contains($m, 'OrderApiController::raw()')),
            implode("\n", $messages));
        // a DTO inside a vague REST body is never a boot error: {} and a DEBUG line
        $map = $doc['paths']['/orders/map']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame([], $map);
        $this->assertTrue((bool)array_filter($messages, fn($m) => str_starts_with($m, 'debug:') && str_contains($m, 'vagueDto')));
        $this->assertTrue($doc['paths']['/orders/{id}']['delete']['deprecated']);
    }

    public function testStreamingSseResponseUsesItemSchemaExtension(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $sse = $doc['paths']['/orders/events']['get']['responses']['200']['content']['text/event-stream'];
        $this->assertSame(['type' => 'string'], $sse['schema']);
        $this->assertSame('#/components/schemas/OrderLineBody', $sse['x-itemSchema']['$ref']);
        $raw = $doc['paths']['/orders/download']['get']['responses']['200']['content'];
        $this->assertSame(['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]], $raw);
    }

    public function testClassConstantTypeFromAnotherNamespace(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $ref = $doc['paths']['/orders/foreign']['get']['responses']['200']['content']['application/json']['schema']['$ref'];
        $this->assertSame('#/components/schemas/ImportedDto', $ref);
    }

    public function testTypedBodyUsesPhpPropertyNames(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $ref = $doc['paths']['/orders/{id}']['get']['responses']['200']['content']['application/json']['schema']['$ref'];
        $this->assertSame('#/components/schemas/OrderBody', $ref);
        $body = $doc['components']['schemas']['OrderBody'];
        $this->assertSame(['fullName', 'id', 'state', 'lines'], array_keys($body['properties']));
        $this->assertFalse(isset($body['required']));
        $this->assertSame('An order as the API returns it', $body['description']);
        $this->assertSame('#/components/schemas/OrderLineBody', $body['properties']['lines']['items']['$ref']);
    }

    public function testDefaultErrorResponsesUseWinterError(): void {
        $doc = self::json(self::doc(OrderApiController::class));
        $get = $doc['paths']['/orders/{id}']['get']['responses'];
        $this->assertSame(['200', '400', '404', '500'], array_map('strval', array_keys($get)));
        $this->assertSame('#/components/responses/NotFound', $get['404']['$ref']);
        $list = $doc['paths']['/orders']['get']['responses'];
        $this->assertSame(['200', '500'], array_map('strval', array_keys($list)));
        $this->assertSame('#/components/schemas/WinterError',
            $doc['components']['responses']['BadRequest']['content']['application/json']['schema']['$ref']);
        $this->assertSame(['timestamp', 'status', 'message', 'error', 'errors', 'truncated', 'code', 'incidentId'],
            array_keys($doc['components']['schemas']['WinterError']['properties']));
        $off = self::json(self::builder(['winter.openapi.defaultErrorResponses' => false])
            ->build(self::mappings(OrderApiController::class), 'default', null));
        $this->assertSame(['200'], array_map('strval', array_keys($off['paths']['/orders/{id}']['get']['responses'])));
        $this->assertFalse(isset($off['components']['responses']));
    }

    public function testProblemDetailsSwitchesErrorSchema(): void {
        $doc = self::json(self::builder([], [
            'errors' => new ProblemDetailErrorResponseSchemaProvider(new ProblemDetailsConfig(true)),
            'strict' => true,
        ])->build(self::mappings(OrderApiController::class), 'default', null));
        $bad = $doc['components']['responses']['BadRequest']['content'];
        $this->assertSame(['application/problem+json'], array_keys($bad));
        $members = array_keys($doc['components']['schemas']['ProblemDetail']['properties']);
        $this->assertSame(array_merge(ProblemDetail::RESERVED, ProblemDetailErrorResponseSchemaProvider::EXTENSIONS), $members);
        $this->assertFalse(isset($doc['components']['schemas']['WinterError']));
    }

    public function testInternalRoutesExcludedByDefault(): void {
        $mappings = self::mappings(OrderApiController::class);
        foreach ($mappings as $m) {
            if (str_contains($m->getId(), 'list')) {
                $m->setBeanClass(OrderApiController::class);
            }
        }
        $doc = self::json(self::builder()->build($mappings, 'default', null));
        $this->assertFalse(isset($doc['paths']['/orders']['get']));
        $all = self::json(self::builder(['winter.openapi.includeInternal' => true])->build($mappings, 'default', null));
        $this->assertTrue(isset($all['paths']['/orders']['get']));
        foreach ($mappings as $m) {
            $m->setBeanClass('');
        }
    }

    public function testExcludePaths(): void {
        $doc = self::json(self::builder(['winter.openapi.excludePaths' => ['^orders/(raw|map)$', 'form']])
            ->build(self::mappings(OrderApiController::class), 'default', null));
        $this->assertFalse(isset($doc['paths']['/orders/raw']));
        $this->assertFalse(isset($doc['paths']['/orders/form']));
        $this->assertTrue(isset($doc['paths']['/orders/{id}']));
    }

    public function testDeterministicOutput(): void {
        $mappings = self::mappings(OrderApiController::class, SecuredApiController::class);
        $opts = ['schemes' => [new BearerSchemes()]];
        $first = json_encode(self::builder([], $opts)->build($mappings, 'default', null));
        for ($i = 0; $i < 5; $i++) {
            shuffle($mappings);
            $this->assertSame($first, json_encode(self::builder([], $opts)->build($mappings, 'default', null)));
        }
        $paths = array_keys(json_decode($first, true)['paths']);
        $sorted = $paths;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $paths);
    }

    public function testEveryRefResolves(): void {
        $doc = self::json(self::builder([], ['schemes' => [new BearerSchemes()]])
            ->build(self::mappings(OrderApiController::class, SecuredApiController::class), 'default', null));
        $refs = [];
        array_walk_recursive($doc, function ($v, $k) use (&$refs) {
            if ($k === '$ref') {
                $refs[] = $v;
            }
        });
        $this->assertTrue(count($refs) > 3);
        foreach ($refs as $ref) {
            [$kind, $name] = explode('/', substr($ref, strlen('#/components/')), 2);
            $this->assertTrue(isset($doc['components'][$kind][$name]), $ref);
        }
    }

    public function testSecuritySchemesAndRequirements(): void {
        $mappings = self::mappings(SecuredApiController::class, DefaultSecuredController::class);
        $doc = self::json(self::builder([], ['schemes' => [new BearerSchemes()]])->build($mappings, 'default', null));
        $this->assertSame('bearer', $doc['components']['securitySchemes']['bearer']['scheme']);
        $this->assertSame([['bearer' => []]], $doc['paths']['/secure/data']['get']['security']);
        $this->assertSame([], $doc['paths']['/secure/public']['get']['security']);
        $this->assertFalse(isset($doc['paths']['/plain']['get']['security']), 'no default requirement: public');
        $defaults = self::json(self::builder([], ['schemes' => [new BearerSchemes([['bearer' => []]])]])->build($mappings, 'default', null));
        $this->assertSame([['bearer' => []]], $defaults['paths']['/plain']['get']['security']);
        $this->assertSame('WINTER-OPENAPI-0002', self::codeOf(fn() => self::builder()->build($mappings, 'default', null)),
            'a requirement naming an undeclared scheme');
    }

    public function testCustomizersAndMcpCrossLink(): void {
        $customizer = new class implements OperationCustomizer {
            public function customize(array $operation, OperationContext $ctx): array {
                $operation['x-seen'] = $ctx->getHttpMethod() . ' ' . $ctx->getPathTemplate() . ' ' . $ctx->getDocumentName();
                $operation['x-body-ref'] = $operation['requestBody']['content']['application/json']['schema']['$ref'] ?? null;
                return $operation;
            }
        };
        $doc = self::json(self::builder([], [
            'customizers' => [$customizer],
            'mcp' => [OrderApiController::class . '::list' => 'order_list'],
        ])->build(self::mappings(OrderApiController::class), 'default', null));
        $this->assertSame('GET /orders default', $doc['paths']['/orders']['get']['x-seen']);
        $this->assertSame('order_list', $doc['paths']['/orders']['get']['x-mcp-tool']);
        $this->assertSame('#/components/schemas/CreateOrderBody', $doc['paths']['/orders']['post']['x-body-ref'],
            'customizers see resolved component refs');
    }

    public function testComponentNameClashIsBootError(): void {
        $this->assertSame('WINTER-OPENAPI-0004', self::codeOf(fn() => self::doc(\winterBootTests\Fixtures\OpenApi\NameClashController::class)));
    }

    public function testExplicitResponseErrorsAreBootErrors(): void {
        $this->assertSame('WINTER-OPENAPI-0005', self::codeOf(fn() => self::doc(BadResponseController::class)));
    }

    public function testConfigValidationFailsClosed(): void {
        $bad = [
            ['winter.openapi.excludePaths' => ['(']],
            ['winter.openapi.operationIdStyle' => 'kebab'],
            ['winter.openapi.enabled' => 'yes'],
            ['winter.openapi.path' => '/'],
            ['winter.openapi.path' => '/../x'],
            ['winter.openapi.servers' => [['url' => 'https://x', 'extra' => 1]]],
            ['winter.openapi.groups' => ['a' => []]],
            ['winter.openapi.ui.enabled' => true],
            ['winter.openapi.errorCodes' => true],
            ['winter.openapi.nope' => 1],
        ];
        foreach ($bad as $i => $props) {
            $this->assertSame('WINTER-OPENAPI-0002', self::codeOf(fn() => OpenApiConfig::fromProperties(new McpTestProps($props))), (string)$i);
        }
        try {
            OpenApiConfig::fromProperties(new McpTestProps(['winter.openapi.ui.enabled' => true]));
        } catch (\Throwable $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'not available in this release'), $e->getMessage());
        }
        $c = OpenApiConfig::fromProperties(new McpTestProps(['server.port' => 1]));
        $this->assertFalse($c->enabled);
        $this->assertSame('/openapi', $c->path);
    }

    public function testEveryExceptionHasSpecificCode(): void {
        ErrorCodeAssert::assertCatalog([OpenApiError::class], ['OPENAPI']);
        $this->assertSame('WINTER-OPENAPI-0001', ErrorCodes::codeOf(new SchemaException('x')));
    }

    // ------------------------------------------------------------ versions

    public function testVersionDocumentsPerSupportedVersion(): void {
        $v = self::versioning(['winter.web.apiVersion.use.header' => 'API-Version',
            'winter.web.apiVersion.supportedVersions' => ['1.0', '1.1', '2.0']]);
        $docs = self::builder([], ['versioning' => $v])->buildAll(self::mappings(VersionedApiController::class));
        $this->assertSame(['v2', 'v1', 'v1.1'], array_keys($docs));
        $ids = fn(array $d) => $d['paths']['/items/{id}']['get']['operationId'];
        $this->assertSame('versionedApiV1', $ids($docs['v1']));
        $this->assertSame('versionedApiV11', $ids($docs['v1.1']), 'a fixed version wins over the baseline');
        $this->assertSame('versionedApiV2', $ids($docs['v2']));
        // A neutral route sharing a path with a versioned one serves the versions nothing else takes.
        $this->assertSame('versionedApiThings', $docs['v1']['paths']['/things']['get']['operationId']);
        $this->assertSame('versionedApiThings', $docs['v1.1']['paths']['/things']['get']['operationId']);
        $this->assertSame('versionedApiThingsV2', $docs['v2']['paths']['/things']['get']['operationId']);
        foreach ($docs as $name => $d) {
            $this->assertTrue(isset($d['paths']['/health']['get']), $name);
            $this->assertSame(substr($name, 1), $d['info']['x-api-version']);
        }
    }

    public function testHeaderQueryStrategies(): void {
        $v = self::versioning(['winter.web.apiVersion.use.header' => 'API-Version',
            'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0'], 'winter.web.apiVersion.defaultVersion' => '1.0']);
        $docs = self::json(self::builder([], ['versioning' => $v])->buildAll(self::mappings(VersionedApiController::class)));
        $this->assertSame(['v1', 'v2'], array_keys($docs), 'the default version first');
        $param = fn(array $d) => array_column($d['paths']['/items/{id}']['get']['parameters'], null, 'name')['API-Version'];
        $this->assertSame(['name' => 'API-Version', 'in' => 'header', 'required' => false,
            'schema' => ['type' => 'string', 'enum' => ['1']]], $param($docs['v1']));
        $this->assertTrue($param($docs['v2'])['required']);
        $this->assertFalse(isset($docs['v1']['paths']['/health']['get']['parameters']), 'neutral operations get no version');

        $q = self::versioning(['winter.web.apiVersion.use.query' => 'v', 'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0']]);
        $docs = self::json(self::builder([], ['versioning' => $q])->buildAll(self::mappings(VersionedApiController::class)));
        $this->assertSame('query', array_column($docs['v2']['paths']['/items/{id}']['get']['parameters'], null, 'name')['v']['in']);
    }

    public function testPathStrategyPrefixesVersionedOnly(): void {
        $v = self::versioning(['winter.web.apiVersion.use.path' => 0, 'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0']]);
        $docs = self::json(self::builder([], ['versioning' => $v])->buildAll(self::mappings(VersionedApiController::class)));
        $this->assertSame(['/health', '/things', '/v2/items/{id}', '/v2/things'], array_keys($docs['v2']['paths']));
        $this->assertSame(['/health', '/things', '/v1/items/{id}'], array_keys($docs['v1']['paths']));
        $this->assertSame('versionedApiV2', $docs['v2']['paths']['/v2/items/{id}']['get']['operationId']);
    }

    public function testDeprecatedVersionMarksOperationsAndHeaders(): void {
        $v = self::versioning(['winter.web.apiVersion.use.header' => 'API-Version',
            'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0'],
            'winter.web.apiVersion.deprecations' => [['version' => '1.0', 'sunset' => '2027-06-30', 'link' => 'https://example.com/v2']]]);
        $docs = self::json(self::builder([], ['versioning' => $v])->buildAll(self::mappings(VersionedApiController::class)));
        $op = $docs['v1']['paths']['/items/{id}']['get'];
        $this->assertTrue($op['deprecated']);
        $this->assertSame(['Sunset', 'Link'], array_keys($op['responses']['200']['headers']));
        $this->assertTrue(str_contains($docs['v1']['info']['description'], 'sunset 2027-06-30'));
        $this->assertFalse(isset($docs['v1']['paths']['/health']['get']['deprecated']), 'neutral operations are not marked');
        $this->assertFalse(isset($docs['v2']['paths']['/items/{id}']['get']['deprecated']));
    }

    public function testSamePathAndMethodTwiceInOneDocumentIsBootError(): void {
        $v = self::versioning(['winter.web.apiVersion.use.header' => 'API-Version', 'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0']]);
        $builder = self::builder(['winter.openapi.versionDocuments' => false], ['versioning' => $v]);
        $this->assertSame('WINTER-OPENAPI-0006', self::codeOf(fn() => $builder->buildAll(self::mappings(VersionedApiController::class))));
    }
}
