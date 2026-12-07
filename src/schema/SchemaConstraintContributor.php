<?php
declare(strict_types=1);

namespace dev\winterframework\schema;

/**
 * Adds JSON Schema keywords (minLength, pattern, format, minimum...) for
 * the constraints declared on a DTO property or a parameter.
 */
interface SchemaConstraintContributor {

    /** @return array the schema with keywords added; never weaker than the input */
    public function contribute(\ReflectionProperty|\ReflectionParameter $target, array $schema): array;
}
