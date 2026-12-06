<?php
/** @noinspection PhpUnused */
declare(strict_types=1);

namespace dev\winterframework\core\web\config;

use dev\winterframework\core\web\HandlerArgumentResolver;
use dev\winterframework\core\web\HandlerInterceptor;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\core\web\RequestContextPropagator;

class InterceptorRegistry {

    /**
     * @var HandlerInterceptor[][]
     */
    protected array $interceptors = [];

    /**
     * @var RequestContextPropagator[]
     */
    protected array $contextPropagators = [];

    /**
     * @var HandlerArgumentResolver[]
     */
    protected array $argumentResolvers = [];

    public function addInterceptor(HandlerInterceptor $interceptor, string ...$regexPaths): void {
        foreach ($regexPaths as $regexPath) {
            if (@preg_match('/' . $regexPath . '/', 'test string') === false) {   // the error below names the pattern
                throw new InvalidSyntaxException('HandlerInterceptor Path expression is invalid "' . $regexPath . '"')
                    ->withWinterErrorCode(WebError::INVALID_INTERCEPTOR_PATTERN);
            }
            if (!isset($this->interceptors[$regexPath])) {
                $this->interceptors[$regexPath] = [];
            }
            $this->interceptors[$regexPath][spl_object_id($interceptor)] = $interceptor;
        }
    }

    public function getInterceptors(): array {
        return $this->interceptors;
    }

    /**
     * Carries request-scoped context into later coroutines of the same
     * request (every WebSocket message and close); see
     * {@see RequestContextPropagator}. restore() runs in registration order,
     * clear() in reverse.
     */
    public function addContextPropagator(RequestContextPropagator $propagator): void {
        $this->contextPropagators[spl_object_id($propagator)] = $propagator;
    }

    /** @return RequestContextPropagator[] */
    public function getContextPropagators(): array {
        return array_values($this->contextPropagators);
    }

    /**
     * Adds a resolver for unannotated, class-typed endpoint parameters
     * (2.4+); see {@see HandlerArgumentResolver}. Resolvers are consulted in
     * registration order; adding the same object twice keeps one entry.
     */
    public function addArgumentResolver(HandlerArgumentResolver $resolver): void {
        $this->argumentResolvers[spl_object_id($resolver)] = $resolver;
    }

    /** @return HandlerArgumentResolver[] */
    public function getArgumentResolvers(): array {
        return array_values($this->argumentResolvers);
    }

    /** The first resolver that supports the type, or null. */
    public static function resolverFor(array $resolvers, \ReflectionNamedType $type): ?HandlerArgumentResolver {
        if ($type->isBuiltin()) {
            return null;
        }
        foreach ($resolvers as $resolver) {
            if ($resolver->supports($type)) {
                return $resolver;
            }
        }
        return null;
    }

}
