<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiapp;

use dev\winterframework\ai\chat\ChatModel;
use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\test\ai\FakeChatModel;
use dev\winterframework\util\concurrent\CancellationToken;

/**
 * Stateless script: "call:<tool>" asks for that tool with {"id": 42}; after
 * tool results it answers with the results; anything else is echoed. The
 * tools the model was offered are listed in the answer.
 */
class ScriptedModel implements ChatModel {
    public function stream(ChatRequest $request, callable $onText, ?CancellationToken $cancel = null): ChatResponse {
        $last = $request->messages[count($request->messages) - 1];
        $offered = implode(',', array_map(fn($t) => $t->name, $request->tools));
        if ($last->role === Role::Tool) {
            $parts = [];
            foreach ($last->toolResults() as $r) {
                $parts[] = $r->text . ($r->isError ? '!' : '');
            }
            $response = FakeChatModel::text('results: ' . implode(' | ', $parts) . ' [' . $offered . ']');
        } elseif (str_starts_with($last->text(), 'call:')) {
            $response = FakeChatModel::toolCall(substr($last->text(), 5), ['id' => 42]);
        } else {
            $response = FakeChatModel::text('echo ' . $last->text() . ' [' . $offered . ']');
        }
        if ($response->text() !== '') {
            $onText($response->text());
        }
        return $response;
    }

    public function getProvider(): string {
        return 'fake';
    }

    public function getDefaultModel(): string {
        return 'scripted';
    }

    public function maxToolNameLength(): int {
        return 64;
    }
}
