<?php
declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/mcp/Sub/ImportedDto.php';
require_once __DIR__ . '/fixtures/mcp/McpFixtures.php';
require_once __DIR__ . '/fixtures/schema/McpGolden.php';
require_once __DIR__ . '/fixtures/schema/TypedBodyFixtures.php';

use dev\winterframework\exception\code\McpError;
use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\mcp\exception\McpSchemaException;
use dev\winterframework\mcp\schema\McpSchemaDeriver;
use dev\winterframework\schema\SchemaConstraintContributor;
use dev\winterframework\schema\SchemaDeriver;
use dev\winterframework\schema\SchemaException;
use dev\winterframework\schema\SchemaMode;
use ReflectionClass;
use winterBootTests\Fixtures\Mcp\CategoryNode;
use winterBootTests\Fixtures\Mcp\CreateOrder;
use winterBootTests\Fixtures\Mcp\OrderView;
use winterBootTests\Fixtures\Schema\McpGolden;
use winterBootTests\Fixtures\Schema\TypedCustomer;
use winterBootTests\Fixtures\Schema\TypedEnvelope;
use winterBootTests\Support\TestCase;

class SchemaExtractionTest extends TestCase {

    public function testMcpOutputIsByteIdenticalToBeforeTheExtraction(): void {
        $golden = file_get_contents(__DIR__ . '/fixtures/schema/mcp-golden.json');
        $this->assertSame($golden, McpGolden::render());
    }

    public function testSharedDeriverMatchesMcpOutputForFixtures(): void {
        foreach ([CreateOrder::class, OrderView::class, CategoryNode::class] as $class) {
            $mcp = McpSchemaDeriver::forInput();
            $shared = new SchemaDeriver(SchemaMode::INPUT);
            // json_encode: empty objects are distinct stdClass instances
            $this->assertSame(json_encode($mcp->rootObjectSchema($class, 'r')), json_encode($shared->rootObjectSchema($class, 'r')), $class);
            $this->assertSame(json_encode($mcp->getDefs()), json_encode($shared->getDefs()), $class);
        }
    }

    public function testRefPrefixIsConfigurable(): void {
        $d = new SchemaDeriver(SchemaMode::OUTPUT, '#/components/schemas/', false);
        $schema = $d->valueSchema(null, 'list<OrderView>', new ReflectionClass(OrderView::class), 'v');
        $this->assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OrderView']], $schema);
        $lines = $d->getDefs()['OrderView']['properties']['lines'];
        $this->assertSame('#/components/schemas/OrderLine', $lines['items']['$ref']);
    }

    public function testInlineRootOffGivesComponentRefForRecursiveRoot(): void {
        $d = new SchemaDeriver(SchemaMode::INPUT, '#/components/schemas/', false);
        $root = $d->rootObjectSchema(CategoryNode::class, 'r');
        $this->assertSame(['$ref' => '#/components/schemas/CategoryNode'], $root);
        $json = json_encode($d->getDefs());
        $this->assertFalse(str_contains($json, '"$ref":"#"'), $json);
        $this->assertSame(
            '#/components/schemas/CategoryNode',
            $d->getDefs()['CategoryNode']['properties']['children']['items']['$ref']
        );
    }

    public function testOldExceptionStillCaught(): void {
        $e = null;
        try {
            McpSchemaDeriver::forRestOutput()->valueSchema(null, 'OrderView', new ReflectionClass(OrderView::class), 'v');
        } catch (McpSchemaException $x) {
            $e = $x;
        }
        $this->assertTrue($e instanceof SchemaException);
        $this->assertSame(McpError::SCHEMA->value, $e->getWinterErrorCode()->value);

        $shared = null;
        try {
            (new SchemaDeriver(SchemaMode::REST_BODY))->valueSchema(null, 'OrderView', new ReflectionClass(OrderView::class), 'v');
        } catch (SchemaException $x) {
            $shared = $x;
        }
        $this->assertFalse($shared instanceof McpSchemaException);
        $this->assertSame(OpenApiError::SCHEMA_UNSUPPORTED->value, $shared->getWinterErrorCode()->value);
    }

    public function testDeprecatedNamesStillResolve(): void {
        $this->assertTrue(is_a(\dev\winterframework\mcp\schema\PhpDocTypeParser::class, \dev\winterframework\schema\PhpDocTypeParser::class, true));
        $this->assertTrue(is_a(\dev\winterframework\mcp\schema\McpSchemaValidator::class, \dev\winterframework\schema\SchemaValidator::class, true));
        $this->assertSame(['kind' => 'scalar', 'name' => 'int'], \dev\winterframework\mcp\schema\PhpDocTypeParser::parse('int'));
    }

    public function testTypedBodyUsesPhpPropertyNames(): void {
        $d = new SchemaDeriver(SchemaMode::TYPED_BODY, '#/components/schemas/', false);
        $d->rootObjectSchema(TypedCustomer::class, 'r');
        $c = $d->getDefs()['TypedCustomer'];
        $this->assertSame(['fullName', 'status', 'since', 'raw', 'tags'], array_keys($c['properties']));
        $this->assertFalse(isset($c['required']));
        $this->assertFalse(isset($c['additionalProperties']));
        $this->assertSame(['type' => 'string', 'enum' => ['open', 'paid']], $c['properties']['status']);
        $this->assertSame(['date', 'timezone_type', 'timezone'], array_keys($c['properties']['since']['properties']));
        $this->assertTrue($c['properties']['raw'] instanceof \stdClass, 'JsonSerializable is {}');
        $this->assertSame('{}', json_encode($c['properties']['raw']));

        $out = new SchemaDeriver(SchemaMode::OUTPUT, '#/components/schemas/', false);
        $out->rootObjectSchema(TypedCustomer::class, 'r');
        $this->assertTrue(isset($out->getDefs()['TypedCustomer']['properties']['full_name']));
    }

    public function testTypedBodyAllowsClassesAtAnyDepth(): void {
        $d = new SchemaDeriver(SchemaMode::TYPED_BODY, '#/components/schemas/', false);
        $schema = $d->valueSchema(null, 'array<string, TypedEnvelope>', new ReflectionClass(TypedEnvelope::class), 'v');
        $this->assertSame('#/components/schemas/TypedEnvelope', $schema['additionalProperties']['$ref']);
        $this->assertSame(['$ref' => '#/components/schemas/TypedCustomer'], $d->getDefs()['TypedEnvelope']['properties']['items']['items']);
        $this->assertThrows(SchemaException::class, function () use ($d) {
            $d->valueSchema(null, 'Carrier', new ReflectionClass(\winterBootTests\Fixtures\Mcp\OrderView::class), 'v');
        });
    }

    public function testContributorsAddKeywordsToPropertiesAndParameters(): void {
        $c = new class implements SchemaConstraintContributor {
            public function contribute(\ReflectionProperty|\ReflectionParameter $target, array $schema): array {
                if ($target->getName() === 'street' || $target->getName() === 'q') {
                    $schema['minLength'] = 1;
                }
                return $schema;
            }
        };
        $d = new SchemaDeriver(SchemaMode::INPUT, '#/$defs/', true, [$c]);
        $schema = $d->rootObjectSchema(\winterBootTests\Fixtures\Mcp\Address::class, 'r');
        $this->assertSame(1, $schema['properties']['street']['minLength']);
        $this->assertFalse(isset($schema['properties']['city']['minLength']));
        $param = (new \ReflectionFunction(fn(string $q) => $q))->getParameters()[0];
        $this->assertSame(['type' => 'string', 'minLength' => 1], $d->applyContributors($param, ['type' => 'string']));
    }
}
