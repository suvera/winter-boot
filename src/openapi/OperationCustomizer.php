<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

/** Last-chance edit of one OpenAPI operation (2.4+); beans run sorted by class name. */
interface OperationCustomizer {

    public function customize(array $operation, OperationContext $ctx): array;
}
