<?php

declare(strict_types=1);

namespace dev\winterframework\core\web;

use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Supplies a value for an unannotated, class-typed endpoint parameter
 * (2.4+), such as a security module's `Principal`. Registered with
 * {@see \dev\winterframework\core\web\config\InterceptorRegistry::addArgumentResolver()};
 * the first resolver that supports the type wins, after the built-in
 * `HttpRequest` and `ResponseEntity`.
 *
 * Register resolvers in a module's `init()` or the app's
 * `WebMvcConfigurer`: MCP service tools are derived at boot, after both,
 * and leave a resolver-claimed parameter out of their input schema.
 *
 * resolve() runs in the request's coroutine and may throw an
 * `HttpRestException` (for example 401), which the dispatcher renders with
 * its status. Resolvers are shared by every request: keep no per-request
 * state in fields.
 */
interface HandlerArgumentResolver {

    /** Whether this resolver supplies parameters of the type; called at boot and per request. */
    public function supports(ReflectionNamedType $type): bool;

    /** The value for the parameter; null only when the parameter allows null. */
    public function resolve(HttpRequest $request, ResponseEntity $response, ReflectionParameter $parameter): mixed;
}
