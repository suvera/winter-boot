<?php
declare(strict_types=1);

namespace winterBootTests\Fixtures\OpenApi;

use dev\winterframework\openapi\SecuritySchemeProvider;
use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\stereotype\openapi\ApiResponse;
use dev\winterframework\stereotype\openapi\Operation;
use dev\winterframework\stereotype\openapi\Param;
use dev\winterframework\stereotype\openapi\Schema;
use dev\winterframework\stereotype\openapi\SecurityRequirement;
use dev\winterframework\stereotype\openapi\Tag;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\DeleteMapping;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\PutMapping;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\validation\constraints\Email;
use dev\winterframework\validation\constraints\Length;
use dev\winterframework\validation\constraints\NotBlank;
use dev\winterframework\validation\constraints\NotNull;
use dev\winterframework\validation\constraints\Pattern;
use dev\winterframework\validation\constraints\Range;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\http\StreamingResponseEntity;
use winterBootTests\Fixtures\Mcp\Sub\ImportedDto;

enum OrderState: string {
    case Open = 'open';
    case Paid = 'paid';
}

class CreateOrderBody {
    /** Who orders. */
    #[NotBlank]
    #[Length(max: 40)]
    public string $customer;
    #[Range(min: 1, max: 99)]
    public int $qty = 1;
    #[Email]
    public ?string $email = null;
    #[JsonProperty('promo_code')]
    #[Pattern('/^[A-Z]{3}\d+$/')]
    public ?string $promoCode = null;
    #[Pattern('/(?<=x)y/')]
    public ?string $lookbehind = null;
}

#[Schema(description: 'An order as the API returns it')]
class OrderBody {
    #[JsonProperty(name: 'full_name')]
    public string $fullName;
    public int $id;
    public OrderState $state;
    /** @var list<OrderLineBody> */
    public array $lines = [];
    private string $secret = 'x';
}

class OrderLineBody {
    public string $sku;
}

#[RestController]
#[RequestMapping(path: 'orders')]
#[Tag('orders', 'Order operations')]
class OrderApiController {

    /**
     * Get one order.
     *
     * Reads the order and its lines.
     *
     * @param int $id the order id
     * @param int $limit page size
     */
    #[GetMapping(path: '{id}')]
    #[ApiResponse(200, type: 'OrderBody')]
    public function get(
        #[PathVariable] int $id,
        #[RequestParam(source: 'header')] string $authorization = 'Bearer default',
        #[RequestParam(source: 'get')] int $limit = 10,
        #[RequestParam(source: 'cookie', required: false)] ?string $session = null,
        #[RequestParam(source: 'get', required: false)] #[\SensitiveParameter] string $pin = '1234',
        #[RequestParam(source: 'get', required: false)] #[Param(description: 'Locale code', example: 'en')] string $locale = 'en',
    ): ResponseEntity {
        return ResponseEntity::ok();
    }

    #[PostMapping(path: '')]
    #[ApiResponse(201, description: 'Created', type: 'OrderBody', headers: ['Location' => 'The new order'])]
    public function create(#[RequestBody] CreateOrderBody $order): ResponseEntity {
        return ResponseEntity::ok();
    }

    /**
     * @return list<array{id: int, total: float}> the orders
     */
    #[GetMapping(path: '')]
    public function list(): array {
        return [];
    }

    #[RequestMapping(path: 'any')]
    public function any(): string {
        return '';
    }

    #[GetMapping(path: 'raw')]
    public function raw(): OrderBody {
        return new OrderBody();
    }

    #[DeleteMapping(path: '{id}')]
    #[Operation(summary: 'Delete one', deprecated: true)]
    public function remove(#[PathVariable] int $id): void {
    }

    #[GetMapping(path: 'hidden')]
    #[Operation(hidden: true)]
    public function hidden(): string {
        return '';
    }

    #[PutMapping(path: ['a/{id}', 'b/{id}'])]
    public function twoPaths(#[PathVariable] string $id): string {
        return $id;
    }

    #[PutMapping(path: 'text/{id}')]
    public function text(#[PathVariable] string $id, #[RequestBody] string $text): string {
        return $text;
    }

    #[PostMapping(path: 'form')]
    public function form(#[RequestParam(source: 'post')] string $name, #[RequestParam(source: 'post', required: false)] int $age = 0): string {
        return $name;
    }

    #[GetMapping(path: 'code/{code}')]
    public function byCode(
        #[PathVariable] #[NotBlank] #[Length(max: 8)] string $code,
        #[RequestParam(source: 'get', required: false)] #[NotNull] ?string $q = null,
    ): string {
        return $code;
    }

    #[GetMapping(path: 'events')]
    #[ApiResponse(200, type: 'OrderLineBody', mediaType: 'text/event-stream')]
    public function events(): StreamingResponseEntity {
        throw new \LogicException('not called');
    }

    #[GetMapping(path: 'download')]
    public function download(): StreamingResponseEntity {
        throw new \LogicException('not called');
    }

    #[GetMapping(path: 'foreign')]
    #[ApiResponse(200, type: ImportedDto::class)]
    public function foreign(): ResponseEntity {
        return ResponseEntity::ok();
    }

    /** @return array<string, OrderBody> */
    #[GetMapping(path: 'map')]
    public function vagueDto(): array {
        return [];
    }
}

#[RestController]
#[SecurityRequirement('bearer')]
class SecuredApiController {

    #[GetMapping(path: 'secure/data')]
    public function data(): string {
        return '';
    }

    #[GetMapping(path: 'secure/public')]
    #[SecurityRequirement('')]
    public function open(): string {
        return '';
    }
}

#[RestController]
class DefaultSecuredController {
    #[GetMapping(path: 'plain')]
    public function plain(): string {
        return '';
    }
}

final class BearerSchemes implements SecuritySchemeProvider {
    public function __construct(private readonly array $defaults = []) {
    }

    public function securitySchemes(): array {
        return ['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT']];
    }

    public function defaultRequirements(): array {
        return $this->defaults;
    }
}

#[RestController]
class ClashAController {
    #[GetMapping(path: 'clash/a')]
    #[Operation(operationId: 'same')]
    public function a(): string {
        return '';
    }
}

#[RestController]
class ClashBController {
    #[GetMapping(path: 'clash/b')]
    #[Operation(operationId: 'same')]
    public function b(): string {
        return '';
    }
}

#[RestController]
class BadResponseController {
    #[GetMapping(path: 'bad')]
    #[ApiResponse(200, type: 'list<NoSuchDto>')]
    public function bad(): string {
        return '';
    }
}

#[RestController]
class VersionedApiController {
    #[GetMapping(path: 'items/{id}', version: '1.0+')]
    public function v1(#[PathVariable] int $id): string {
        return 'v1';
    }

    #[GetMapping(path: 'items/{id}', version: '2.0+')]
    public function v2(#[PathVariable] int $id): string {
        return 'v2';
    }

    #[GetMapping(path: 'items/{id}', version: '1.1')]
    public function v11(#[PathVariable] int $id): string {
        return 'v1.1';
    }

    #[GetMapping(path: 'health')]
    public function health(): string {
        return 'ok';
    }

    #[GetMapping(path: 'things')]
    public function things(): string {
        return 'neutral';
    }

    #[GetMapping(path: 'things', version: '2.0+')]
    public function thingsV2(): string {
        return 'v2';
    }
}

#[Schema(name: 'Shared')]
class SharedOne {
    public int $a;
}

#[Schema(name: 'Shared')]
class SharedTwo {
    public string $b;
}

#[RestController]
class NameClashController {
    #[GetMapping(path: 'clash/name')]
    #[ApiResponse(200, type: 'SharedOne')]
    #[ApiResponse(201, type: 'SharedTwo')]
    public function both(): string {
        return '';
    }
}
