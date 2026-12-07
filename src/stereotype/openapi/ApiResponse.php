<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\openapi;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/** One documented OpenAPI response (2.4+); repeatable. Overrides the derived response for the same status. */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class ApiResponse implements StereoType {
    /**
     * @param int|string $status 200, 404, "4XX" or "default"
     * @param string|null $type class whose shape the body has (as json_encode() renders it), or a
     *        PHPDoc type such as "list<UserView>" or "array{id: int, name: string}"
     * @param string $mediaType default application/json
     * @param array|null $schema explicit JSON Schema, wins over $type
     * @param array<string, string> $headers response header name => description
     * @param bool $jsonNames the body is JsonValueCodec output: document #[JsonProperty] names
     */
    public function __construct(
        public int|string $status,
        public string $description = '',
        public ?string $type = null,
        public string $mediaType = 'application/json',
        public ?array $schema = null,
        public array $headers = [],
        public bool $jsonNames = false,
    ) {
    }

    public function init(object $ref): void {
    }
}
