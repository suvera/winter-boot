<?php
declare(strict_types=1);

namespace dev\winterframework\mcp;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\exception\code\AppError;
use dev\winterframework\exception\code\McpError;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\mcp\exception\McpToolDeniedException;
use dev\winterframework\mcp\invoke\McpInvocationResult;
use dev\winterframework\mcp\invoke\McpToolInvoker;
use dev\winterframework\schema\SchemaValidator;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\http\HttpRequest;
use Throwable;

/**
 * Runs one #[McpTool] call (2.4+): argument validation, each
 * McpToolInterceptor's beforeCall, the invoker, result shaping, afterCall,
 * metrics and the log line. /mcp ({@see McpServer}) and the AI tool loop
 * use this same pipeline, so a tool behaves identically for both callers.
 *
 * The channel only changes the log message and the metrics: mcp_tool_calls
 * is recorded for "mcp" only, so existing dashboards do not change.
 * Logs name the tool, outcome and duration; never arguments or results.
 */
final class McpToolExecutor {
    use Wlf4p;

    public const CHANNEL_MCP = 'mcp';
    public const CHANNEL_AGENT = 'agent';

    private bool $metricsRegistered = false;

    public function __construct(
        private readonly McpToolRegistry $registry,
        private readonly McpToolInvoker $invoker,
        private readonly ?ApplicationContext $appCtx = null,
        private ?PrometheusMetricRegistry $metrics = null,
    ) {
    }

    public function getRegistry(): McpToolRegistry {
        return $this->registry;
    }

    /** False when any McpToolInterceptor hides the tool from this request. */
    public function isVisible(McpToolDefinition $tool, HttpRequest $request): bool {
        foreach ($this->interceptors() as $interceptor) {
            if (!$interceptor->isVisible($tool, $request)) {
                return false;
            }
        }
        return true;
    }

    /**
     * $arguments must already be a JSON object (an array that is not a
     * non-empty list); the caller checks the shape and the visibility.
     */
    public function execute(
        McpToolDefinition $tool,
        array $arguments,
        HttpRequest $request,
        string|int|null $callId,
        string $channel = self::CHANNEL_MCP,
    ): McpToolOutcome {
        $started = hrtime(true);
        $ctx = new McpToolContext($tool, $callId, $request, $arguments);
        $outcome = McpInvocationResult::INTERNAL;
        $error = null;
        $result = null;
        try {
            $invalid = SchemaValidator::validate($arguments, $tool->inputSchema);
            if ($invalid !== null) {
                $outcome = McpInvocationResult::TOOL_ERROR;
                $result = McpServer::toolErrorResult($invalid, McpError::TOOL_ARGUMENT->value);
                return new McpToolOutcome($outcome, $result);
            }

            try {
                foreach ($this->interceptors() as $interceptor) {
                    $interceptor->beforeCall($tool, $ctx);
                }
            } catch (McpToolDeniedException $e) {
                $outcome = McpInvocationResult::DENIED;
                $error = $e;
                self::logInfo(self::label($channel) . ' tool call denied', ['tool' => $tool->name, 'reason' => $e->getMessage()]);
                $result = McpServer::toolErrorResult('not permitted', McpError::TOOL_DENIED->value);
                return new McpToolOutcome($outcome, $result);
            }

            $invoked = $this->invoker->invoke($tool, $arguments, $ctx);
            $outcome = $invoked->status;
            if (!$invoked->isOk()) {
                $result = McpServer::toolErrorResult($invoked->message, match ($invoked->status) {
                    McpInvocationResult::DENIED => McpError::TOOL_DENIED->value,
                    McpInvocationResult::INTERNAL => McpError::INTERNAL->value,
                    default => $invoked->errorCode ?? AppError::UNCODED->value,
                });
                return new McpToolOutcome($outcome, $result);
            }
            $shaped = McpServer::shapeResult($tool, $invoked);
            if ($shaped === null) {
                $outcome = McpInvocationResult::INTERNAL;
                $result = McpServer::toolErrorResult('internal error', McpError::INTERNAL->value);
                return new McpToolOutcome($outcome, $result);
            }
            $result = $shaped;
            return new McpToolOutcome($outcome, $result);
        } catch (Throwable $e) {
            $error = $e;
            $outcome = McpInvocationResult::INTERNAL;
            self::logException($e, self::label($channel) . ' tool "' . $tool->name . '" failed. ');
            $result = McpServer::toolErrorResult('internal error', McpError::INTERNAL->value);
            return new McpToolOutcome($outcome, $result);
        } finally {
            $ms = (hrtime(true) - $started) / 1e6;
            $ctx->setOutcome($outcome);
            foreach ($this->interceptors() as $interceptor) {
                try {
                    $interceptor->afterCall($tool, $ctx, $error);
                } catch (Throwable $e) {
                    self::logException($e, 'McpToolInterceptor::afterCall failed. ');
                }
            }
            if ($channel === self::CHANNEL_MCP) {
                $this->record($tool->name, $outcome, $ms);
            }
            self::logInfo(self::label($channel) . ' tool call', [
                'tool' => $tool->name,
                'outcome' => $outcome,
                'ms' => round($ms, 1),
            ]);
        }
    }

    /** @return McpToolInterceptor[] */
    public function interceptors(): array {
        return $this->registry->interceptors($this->appCtx);
    }

    private static function label(string $channel): string {
        return $channel === self::CHANNEL_AGENT ? 'AI' : 'MCP';
    }

    private function record(string $tool, string $outcome, float $ms): void {
        if ($this->metrics === null && $this->appCtx?->hasBeanByClass(PrometheusMetricRegistry::class)) {
            // Resolved on first use: the bean may not exist yet when the endpoint is built.
            $this->metrics = $this->appCtx->beanByClass(PrometheusMetricRegistry::class);
        }
        if ($this->metrics === null) {
            return;
        }
        try {
            if (!$this->metricsRegistered) {
                $this->metrics->getOrRegisterCounter('mcp_tool_calls', 'MCP tool calls', ['tool', 'outcome']);
                $this->metrics->getOrRegisterHistogram(
                    'mcp_tool_duration',
                    'MCP tool call duration (seconds)',
                    ['tool'],
                    [0.01, 0.1, 1, 5]
                );
                $this->metricsRegistered = true;
            }
            // Tool names come from code (bounded); unknown names never reach here.
            $this->metrics->incr('mcp_tool_calls', [$tool, $outcome]);
            $this->metrics->observe('mcp_tool_duration', $ms / 1000, [$tool]);
        } catch (Throwable $e) {
            self::logException($e, 'MCP metrics failed. ');
        }
    }
}
