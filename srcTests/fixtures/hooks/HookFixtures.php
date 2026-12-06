<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Hooks;

use dev\winterframework\core\web\HandlerArgumentResolver;
use dev\winterframework\core\web\HandlerInterceptor;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\stereotype\mcp\McpTool;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

/** The value a resolver supplies (stands in for a security Principal). */
final class HookCaller {
    public function __construct(public readonly string $name) {
    }
}

/** Supplies HookCaller from the X-Caller header; 401 without it. */
final class HookCallerResolver implements HandlerArgumentResolver {
    public int $calls = 0;

    public function supports(ReflectionNamedType $type): bool {
        return $type->getName() === HookCaller::class;
    }

    public function resolve(HttpRequest $request, ResponseEntity $response, ReflectionParameter $parameter): mixed {
        $this->calls++;
        $name = $request->getHeaders()->getFirst('X-Caller');
        if ($name === null || $name === '') {
            throw new HttpRestException(HttpStatus::$UNAUTHORIZED, 'Unauthorized');
        }
        return new HookCaller($name);
    }
}

/** A second resolved type, registered by an application WebMvcConfigurer. */
final class HookTenant {
    public function __construct(public readonly string $id) {
    }
}

/** Supplies HookTenant from the X-Tenant header. */
final class HookTenantResolver implements HandlerArgumentResolver {
    public function supports(ReflectionNamedType $type): bool {
        return $type->getName() === HookTenant::class;
    }

    public function resolve(HttpRequest $request, ResponseEntity $response, ReflectionParameter $parameter): mixed {
        return new HookTenant((string)$request->getHeaders()->getFirst('X-Tenant'));
    }
}

/** Records, per preHandle, what the request attributes held. */
final class HookRecorder implements HandlerInterceptor {
    /** @var array<int, array{name: string, route: mixed, routingPath: mixed, wsPath: mixed}> */
    public array $seen = [];

    public function __construct(private string $name = 'rec') {
    }

    public function preHandle(HttpRequest $request, ResponseEntity $response): bool {
        $this->seen[] = [
            'name' => $this->name,
            'route' => $request->getAttribute('winter.web.route'),
            'routingPath' => $request->getAttribute('winter.web.routingPath'),
            'wsPath' => $request->getAttribute('winter.web.websocket.path'),
        ];
        return true;
    }

    public function postHandle(HttpRequest $request, ResponseEntity $response): void {
    }

    public function afterCompletion(HttpRequest $request, ResponseEntity $response, ?Throwable $ex = null): void {
    }
}

#[RestController]
final class HookController {
    #[GetMapping(path: '/who')]
    public function who(HookCaller $caller): array {
        return ['name' => $caller->name];
    }

    #[GetMapping(path: '/admin/x')]
    public function adminX(): array {
        return ['ok' => true];
    }
}

#[Service]
final class HookTools {
    #[McpTool(description: 'Greets the caller.', name: 'greet_caller')]
    public function greet(HookCaller $caller, string $greeting = 'hi'): array {
        return ['text' => $greeting . ' ' . $caller->name];
    }
}
