<?php
declare(strict_types=1);

namespace dev\winterframework\openapi\schema;

use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\schema\SchemaDeriver;
use dev\winterframework\schema\SchemaMode;
use dev\winterframework\stereotype\openapi\Schema;
use ReflectionClass;

/**
 * SchemaDeriver for one OpenAPI document: components/schemas references,
 * no root inlining, #[Schema] metadata on DTO classes. Each mode keeps its
 * own definitions; the builder merges them into one components map.
 */
final class OpenApiSchemaDeriver extends SchemaDeriver {

    /** @var array<string, string> explicit #[Schema(name:)] => class, shared by the document's derivers */
    private array $explicit;

    public function __construct(SchemaMode $mode, string $refPrefix, array $contributors, array &$explicitNames) {
        parent::__construct($mode, $refPrefix, false, $contributors);
        $this->explicit = &$explicitNames;
    }

    private static function schemaAttr(ReflectionClass $ref): ?Schema {
        $attr = $ref->getAttributes(Schema::class)[0] ?? null;
        return $attr?->newInstance();
    }

    protected function overrideClassSchema(ReflectionClass $ref): ?array {
        return self::schemaAttr($ref)?->schema;
    }

    protected function decorateClassSchema(ReflectionClass $ref, array $schema): array {
        $attr = self::schemaAttr($ref);
        if ($attr === null) {
            return $schema;
        }
        if ($attr->title !== '') {
            $schema['title'] = $attr->title;
        }
        if ($attr->description !== '') {
            $schema['description'] = $attr->description;
        }
        if ($attr->example !== null) {
            $schema['examples'] = [$attr->example];
        }
        return $schema;
    }

    protected function preferredDefName(ReflectionClass $ref): string {
        $name = self::schemaAttr($ref)?->name;
        if ($name === null || $name === '') {
            return $ref->getShortName();
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $name) !== 1) {
            throw new WinterException('#[Schema(name:)] of ' . $ref->getName()
                . ' must match ^[A-Za-z0-9._-]{1,128}$')->withWinterErrorCode(OpenApiError::COMPONENT_NAME_CLASH);
        }
        $owner = $this->explicit[$name] ?? null;
        if ($owner !== null && $owner !== $ref->getName()) {
            throw new WinterException('OpenAPI component name "' . $name . '" is declared by both ' . $owner
                . ' and ' . $ref->getName())->withWinterErrorCode(OpenApiError::COMPONENT_NAME_CLASH);
        }
        $this->explicit[$name] = $ref->getName();
        return $name;
    }
}
