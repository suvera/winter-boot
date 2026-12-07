<?php
declare(strict_types=1);

namespace dev\winterframework\ai\tool;

use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\AiError;

use Closure;
use dev\winterframework\schema\SchemaValidator;
use dev\winterframework\web\http\HttpRequest;

/**
 * A programmatic tool: a closure plus an explicit JSON Schema. The
 * arguments are validated against the schema first; a failure goes back
 * to the model as the validator message and the closure does not run.
 * A string result is sent as is, anything else JSON-encoded.
 *
 * ```php
 * $weather = new CallableToolCallback('weather', 'Current weather of a city',
 *     ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
 *     fn(array $args) => $this->weather->now($args['city']));
 * ```
 */
final class CallableToolCallback implements ToolCallback {
    /** @param Closure(array, ?HttpRequest): mixed $fn */
    public function __construct(
        private readonly string $name,
        private readonly string $description,
        private readonly array $inputSchema,
        private readonly Closure $fn,
    ) {
        if (preg_match('/^[A-Za-z0-9_.\-]{1,128}$/D', $name) !== 1) {
            throw new WinterInvalidArgumentException('Tool name must match [A-Za-z0-9_.-]{1,128}')
                ->withWinterErrorCode(AiError::INVALID_USE);
        }
    }

    public function getName(): string {
        return $this->name;
    }

    public function getDescription(): string {
        return $this->description;
    }

    public function getInputSchema(): array {
        return $this->inputSchema;
    }

    public function call(array $arguments, ?HttpRequest $request): ToolResult {
        $invalid = SchemaValidator::validate($arguments, $this->inputSchema);
        if ($invalid !== null) {
            return ToolResult::error($invalid);
        }
        $value = ($this->fn)($arguments, $request);
        if ($value instanceof ToolResult) {
            return $value;
        }
        if (is_string($value)) {
            return new ToolResult($value);
        }
        return new ToolResult($value === null ? 'ok'
            : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
