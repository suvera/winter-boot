<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

use dev\winterframework\reflection\ClassResource;
use dev\winterframework\stereotype\ErrorCodes as ErrorCodesMarker;

/**
 * Boot step 11.4a (2.4+), after loadModules() and before the server starts:
 * registers every scanned enum marked #[ErrorCodes], then freezes the
 * catalog. Pure: no I/O.
 */
final class ErrorCatalogBootstrap {

    /** @param iterable<ClassResource> $resources */
    public static function finish(ErrorCodeCatalog $catalog, iterable $resources): void {
        foreach ($resources as $res) {
            if ($res->getAttribute(ErrorCodesMarker::class) === null) {
                continue;
            }
            $enum = $res->getClass()->getName();
            $catalog->register($enum, self::areasOf($enum));
        }
        $catalog->freeze();
    }

    /**
     * The areas of an application enum are the areas of its own codes.
     *
     * @return string[]
     */
    public static function areasOf(string $enum): array {
        $areas = [];
        if (enum_exists($enum) && is_a($enum, ErrorCode::class, true)) {
            foreach ($enum::cases() as $case) {
                $areas[ErrorCodes::areaOf((string)$case->value)] = true;
            }
        }
        return array_keys($areas);
    }
}
