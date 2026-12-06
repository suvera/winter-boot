<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Validation;

use Attribute;
use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AopStereoType;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\validation\Validated;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\validation\ConstraintContext;
use dev\winterframework\validation\constraints\AbstractConstraint;
use dev\winterframework\validation\constraints\Email;
use dev\winterframework\validation\constraints\Length;
use dev\winterframework\validation\constraints\NotBlank;
use dev\winterframework\validation\constraints\NotEmpty;
use dev\winterframework\validation\constraints\NotNull;
use dev\winterframework\validation\constraints\Pattern;
use dev\winterframework\validation\constraints\Range;
use dev\winterframework\validation\constraints\Size;
use dev\winterframework\validation\constraints\Valid;
use dev\winterframework\web\http\ResponseEntity;
use Throwable;

// ------------------------------------------------------------ DTOs

class VAddress {
    #[JsonProperty] #[NotBlank] #[Length(max: 120)]
    public string $street = '';

    #[JsonProperty(name: 'zip')] #[Pattern('/^\d{5}$/', message: 'must be 5 digits')]
    public ?string $zipCode = null;
}

class VCreateUser {
    #[JsonProperty] #[NotBlank] #[Length(min: 3, max: 32)] #[Pattern('/^[a-z0-9_]+$/')]
    public string $username;

    #[JsonProperty] #[NotBlank] #[Email]
    public string $email;

    #[JsonProperty] #[Range(min: 13, max: 130)]
    public ?int $age = null;

    #[JsonProperty(listClass: VAddress::class)] #[Size(min: 1, max: 5)] #[Valid]
    public array $addresses = [];
}

class VUninit {
    #[NotNull]
    public string $name;

    #[NotNull]
    public ?string $other = 'x';
}

final class VItem {
    #[NotBlank]
    public ?string $sku = null;

    public function __construct(?string $sku = null) {
        $this->sku = $sku;
    }
}

class VOrder {
    #[Valid]
    public array $items = [];

    #[Valid]
    public ?VItem $main = null;

    /** Not cascaded. */
    public ?VItem $plain = null;
}

class VNode {
    #[NotBlank]
    public ?string $label = 'n';

    #[Valid]
    public ?VNode $next = null;
}

trait VTraitProps {
    #[NotBlank]
    public ?string $fromTrait = null;
}

class VParentDto {
    #[NotBlank]
    private ?string $secret = null;

    #[NotNull]
    public ?string $inherited = null;
}

class VChildDto extends VParentDto {
    use VTraitProps;

    #[Length(max: 2)]
    public ?string $own = 'long';
}

class VGroupDto {
    #[NotBlank]
    public ?string $always = null;

    #[NotBlank(groups: ['create'])]
    public ?string $onCreate = null;
}

class VManyErrors {
    #[Valid]
    public array $items = [];
}

/** Custom constraint: records calls, rejects "taken". */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class VUsernameAvailable extends AbstractConstraint {
    /** @var string[] */
    public static array $calls = [];
    public static ?object $seenAppCtx = null;

    public function __construct(string $message = 'is already taken', array $groups = []) {
        parent::__construct($message, $groups);
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        self::$calls[] = $ctx->getPath();
        try {
            self::$seenAppCtx = $ctx->getApplicationContext();
        } catch (Throwable) {
            self::$seenAppCtx = null;
        }
        return $value !== 'taken';
    }

    public function getCode(): string {
        return 'UsernameAvailable';
    }
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class VBadCode extends AbstractConstraint {
    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        return true;
    }

    public function getCode(): string {
        return 'bad code!';
    }
}

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class VReusesBuiltinCode extends AbstractConstraint {
    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        return true;
    }

    public function getCode(): string {
        return 'Length';
    }
}

class VBadCodeDto {
    #[VBadCode]
    public ?string $x = null;
}

class VReusedCodeDto {
    #[VReusesBuiltinCode]
    public ?string $x = null;
}

class VSignup {
    #[JsonProperty] #[NotBlank] #[VUsernameAvailable]
    public ?string $username = null;
}

// ------------------------------------------------------- controllers

#[RestController]
class VUserController {
    /** @var array<int, array{method: string, args: array}> */
    public static array $calls = [];

    #[PostMapping(path: '/v/users')]
    public function create(#[RequestBody] VCreateUser $req): array {
        self::$calls[] = ['method' => 'create', 'args' => [$req]];
        return ['ok' => true];
    }

    #[GetMapping(path: '/v/users')]
    public function list(
        #[RequestParam(required: false)] #[Range(min: 1, max: 100)] int $limit = 20,
        #[RequestParam(required: false)] #[Pattern('/^[a-z_]+$/')] string $sort = 'id'
    ): array {
        self::$calls[] = ['method' => 'list', 'args' => [$limit, $sort]];
        return ['limit' => $limit, 'sort' => $sort];
    }

    #[GetMapping(path: '/v/users/{id}')]
    public function get(#[PathVariable] #[Range(min: 1)] int $id): array {
        self::$calls[] = ['method' => 'get', 'args' => [$id]];
        return ['id' => $id];
    }

    #[PostMapping(path: '/v/signup')]
    public function signup(#[RequestBody] VSignup $req): array {
        self::$calls[] = ['method' => 'signup', 'args' => [$req]];
        return ['ok' => true];
    }

    #[GetMapping(path: '/v/plain/{n}')]
    public function plain(#[PathVariable] int $n): array {
        return ['n' => $n];
    }

    #[GetMapping(path: '/v/boom')]
    public function boom(): array {
        throw new \dev\winterframework\exception\HttpRestException(
            \dev\winterframework\web\http\HttpStatus::$CONFLICT,
            'conflict'
        );
    }
}

#[RestController]
class VPathController {
    /** @var array<int, mixed> */
    public static array $seen = [];

    #[GetMapping(path: '/p/flag/{flag}')]
    public function flag(#[PathVariable] bool $flag): array {
        self::$seen[] = $flag;
        return ['flag' => $flag];
    }

    #[GetMapping(path: '/p/num/{n}')]
    public function num(#[PathVariable] int $n): array {
        self::$seen[] = $n;
        return ['n' => $n];
    }

    #[GetMapping(path: '/p/price/{p}')]
    public function price(#[PathVariable] float $p): array {
        self::$seen[] = $p;
        return ['p' => $p];
    }

    #[GetMapping(path: ['/p/a/{id}', '/p/b/{id}'])]
    public function multi(#[PathVariable] #[Range(min: 1)] int $id, #[RequestParam(required: false)] #[NotBlank] ?string $q = 'x'): array {
        return ['id' => $id];
    }

    #[GetMapping(path: '/p/name/{s}')]
    public function name(#[PathVariable] string $s): array {
        self::$seen[] = $s;
        return ['s' => $s];
    }
}

// --------------------------------------------------- AOP spies/guards

class VSpyAspect implements WinterAspect {
    /** @var string[] shared log of every spy aspect, in call order */
    public static array $log = [];

    public function __construct(private string $name, private bool $stop = false) {
    }

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        self::$log[] = $this->name . ':begin';
        if ($this->stop) {
            $exCtx->stopExecution(ResponseEntity::status(\dev\winterframework\web\http\HttpStatus::$FORBIDDEN)->setBody(['denied' => true]));
        }
    }

    public function beginFailed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        self::$log[] = $this->name . ':beginFailed';
    }

    public function commit(AopContext $ctx, AopExecutionContext $exCtx, mixed $result): void {
        self::$log[] = $this->name . ':commit';
    }

    public function commitFailed(AopContext $ctx, AopExecutionContext $exCtx, mixed $result, Throwable $ex): void {
        self::$log[] = $this->name . ':commitFailed';
    }

    public function failed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        self::$log[] = $this->name . ':failed:' . $ex::class;
    }
}

/** Plain (order 0) AOP attribute, built by hand in tests. */
class VSpyStereo implements AopStereoType {
    public function __construct(private WinterAspect $aspect) {
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return $this->aspect;
    }

    public function init(object $ref): void {
    }
}

/** Ordered AOP attribute, built by hand in tests. */
class VOrderedSpyStereo extends VSpyStereo implements OrderedAopStereoType {
    public function __construct(WinterAspect $aspect, private int $order) {
        parent::__construct($aspect);
    }

    public function getOrder(): int {
        return $this->order;
    }
}

// ----------------------------------------------------------- services

#[Service]
class VTransferService {
    public array $calls = [];

    #[Validated]
    public function transfer(#[Pattern('/^[A-Z]{2}\d{20}$/')] string $iban, #[Range(min: 0.01)] float $amount): string {
        $this->calls[] = [$iban, $amount];
        return 'done';
    }

    #[Validated(clientError: true)]
    public function boundary(#[NotBlank] ?string $name = null, #[Valid] ?VSignup $signup = null): string {
        return 'ok';
    }

    #[Validated(groups: ['create'])]
    public function grouped(#[Valid] VGroupDto $dto): string {
        return 'ok';
    }

    #[Validated]
    public function nothing(string $x): string {
        return $x;
    }

    #[Validated(clientError: true)]
    public function custom(#[VUsernameAvailable] string $username): string {
        return 'ok';
    }
}

#[RestController]
class VValidatedController {
    #[GetMapping(path: '/vv')]
    #[Validated]
    public function get(#[RequestParam] #[NotBlank] string $q): array {
        return [];
    }
}

#[RestController]
class VGuardedController implements \dev\winterframework\core\web\ControllerInterceptor {
    public static bool $allow = true;
    /** @var string[] */
    public static array $log = [];

    public function preHandle(\dev\winterframework\web\http\HttpRequest $request, ResponseEntity $response, \ReflectionMethod $handler): bool {
        self::$log[] = 'preHandle';
        if (!self::$allow) {
            $response->withStatus(\dev\winterframework\web\http\HttpStatus::$FORBIDDEN);
        }
        return self::$allow;
    }

    public function postHandle(\dev\winterframework\web\http\HttpRequest $request, ResponseEntity $response, \ReflectionMethod $handler): void {
    }

    #[PostMapping(path: '/g/signup')]
    public function signup(#[RequestBody] VSignup $req, #[RequestParam(required: false)] #[Range(min: 1)] int $n = 1): array {
        self::$log[] = 'invoke';
        return ['ok' => true];
    }
}

#[RestController]
class VServiceController {
    public static ?VTransferService $service = null;

    #[PostMapping(path: '/s/transfer')]
    public function transfer(#[RequestParam] string $iban): array {
        return ['r' => self::$service->transfer($iban, 1.0)];
    }

    #[PostMapping(path: '/s/boundary')]
    public function boundary(#[RequestParam(required: false)] string $name = ''): array {
        return ['r' => self::$service->boundary($name)];
    }
}

#[Service]
class VInnerService {
    #[Validated]
    public function check(#[Range(min: 1)] int $n): int {
        return $n;
    }
}

#[Service]
class VMcpService {
    public static ?VInnerService $inner = null;

    #[\dev\winterframework\stereotype\mcp\McpTool(description: 'Transfer money.', name: 'v_transfer')]
    #[Validated(clientError: true)]
    public function transfer(#[Pattern('/^[A-Z]{2}\d{4}$/')] string $iban, #[Range(min: 0.01)] float $amount): string {
        return 'done';
    }

    #[\dev\winterframework\stereotype\mcp\McpTool(description: 'Own arguments, default 500 mode.', name: 'v_direct')]
    #[Validated]
    public function direct(#[Range(min: 1)] int $n): string {
        return 'ok';
    }

    #[\dev\winterframework\stereotype\mcp\McpTool(description: 'Calls an internal service.', name: 'v_nested')]
    public function nested(int $n): string {
        return (string)self::$inner->check($n);
    }
}

// -------------------------------------------- boot-time / cycle fixtures

class VBadInner {
    #[Pattern('/(unclosed/')]
    public ?string $x = null;
}

class VBadOuter {
    #[Valid]
    public ?VBadInner $inner = null;
}

#[RestController]
class VBadNestedController {
    #[PostMapping(path: '/bad/nested')]
    public function create(#[RequestBody] VBadOuter $req): array {
        return [];
    }
}

final class VCycA {
    #[Valid]
    public ?VCycB $b = null;

    #[VUsernameAvailable]
    public ?string $name = null;
}

final class VCycB {
    #[Valid]
    public ?VCycA $a = null;
}

final class VClosedLeaf {
    #[NotBlank]
    public ?string $v = 'x';
}

final class VClosedRoot {
    #[Valid]
    public ?VClosedLeaf $leaf = null;
}

#[RestController]
class VExtraController {
    #[PostMapping(path: '/x/group')]
    public function group(#[RequestBody(validationGroups: ['create'])] VGroupDto $dto): array {
        return ['ok' => true];
    }

    #[PostMapping(path: '/x/raw')]
    public function raw(#[RequestBody] #[Length(max: 5)] string $raw): array {
        return ['len' => strlen($raw)];
    }
}
