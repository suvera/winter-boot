<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\stereotype\openapi\Operation;
use ReflectionMethod;

/**
 * operationIds of one document: #[Operation(operationId)] or the derived
 * name in the configured style. A method documented more than once (several
 * paths or HTTP methods) keeps the id on its first operation and gets
 * "_<method>" (then "_<n>") on the others. Two methods with one id fail.
 */
final class OperationIdAllocator {

    /** @var array<string, array<int, array>> mapping id => its entries in document order */
    private array $entries = [];

    /** @var array<string, string>|null entry key => operationId */
    private ?array $ids = null;

    public function __construct(private readonly string $style) {
    }

    public function reserve(array $entry): void {
        $this->entries[$entry['id']][] = $entry;
        $this->ids = null;
    }

    public function idFor(array $entry): string {
        $this->ids ??= $this->allocate();
        return $this->ids[self::key($entry)];
    }

    private static function key(array $e): string {
        return $e['id'] . '|' . $e['path'] . '|' . $e['httpMethod'];
    }

    private function allocate(): array {
        $bases = [];
        $owners = [];
        foreach ($this->entries as $id => $entries) {
            /** @var ReflectionMethod $method */
            $method = $entries[0]['method'];
            $explicit = ($method->getAttributes(Operation::class)[0] ?? null)?->newInstance()?->operationId;
            $base = ($explicit !== null && $explicit !== '')
                ? $explicit
                : OpenApiDocumentBuilder::styleId($this->style, $method->getDeclaringClass()->getShortName(), $method->getName());
            if (!OpenApiDocumentBuilder::isValidOperationId($base)) {
                throw new WinterException($id . ': operationId "' . $base . '" must match ^[A-Za-z_][A-Za-z0-9_.-]{0,127}$')
                    ->withWinterErrorCode(OpenApiError::OPERATION_ID_CLASH);
            }
            if (isset($owners[$base])) {
                throw new WinterException('OpenAPI operationId "' . $base . '" is used by both ' . $owners[$base]
                    . ' and ' . $id . '; set #[Operation(operationId:)] on one')
                    ->withWinterErrorCode(OpenApiError::OPERATION_ID_CLASH);
            }
            $owners[$base] = $id;
            $bases[$id] = $base;
        }
        $used = $owners;
        $out = [];
        foreach ($this->entries as $id => $entries) {
            foreach ($entries as $i => $e) {
                if ($i === 0) {
                    $out[self::key($e)] = $bases[$id];
                    continue;
                }
                $candidate = $bases[$id] . '_' . strtolower($e['httpMethod']);
                $n = 2;
                $unique = $candidate;
                while (isset($used[$unique])) {
                    $unique = $candidate . '_' . $n++;
                }
                $used[$unique] = $id;
                $out[self::key($e)] = $unique;
            }
        }
        return $out;
    }
}
