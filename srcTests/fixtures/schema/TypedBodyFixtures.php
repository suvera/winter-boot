<?php
declare(strict_types=1);

namespace winterBootTests\Fixtures\Schema;

use DateTimeImmutable;
use dev\winterframework\stereotype\JsonProperty;
use winterBootTests\Fixtures\Mcp\OrderStatus;

final class RawJson implements \JsonSerializable {
    public function jsonSerialize(): mixed {
        return ['any' => 'thing'];
    }
}

class TypedCustomer {
    #[JsonProperty(name: 'full_name')]
    public string $fullName;
    public OrderStatus $status;
    public DateTimeImmutable $since;
    public RawJson $raw;
    /** @var list<string> */
    public array $tags = [];
    private string $secret = 'x';
    protected int $hidden = 0;
    public static int $count = 0;
}

class TypedEnvelope {
    /** @var list<TypedCustomer> */
    public array $items = [];
}
