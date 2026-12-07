<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\openapi;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/**
 * OpenAPI security requirement (2.4+); repeatable. On a class it applies
 * to every operation; on a method it replaces the class's.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class SecurityRequirement implements StereoType {
    /**
     * @param string $scheme name of a scheme from a SecuritySchemeProvider ("" = explicitly public)
     * @param string[] $scopes OAuth2 scopes
     */
    public function __construct(public string $scheme, public array $scopes = []) {
    }

    public function init(object $ref): void {
    }
}
