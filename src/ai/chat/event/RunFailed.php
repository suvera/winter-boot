<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

use dev\winterframework\exception\code\ErrorCodeSettings;

/**
 * Last event of a failed run, instead of RunFinished. $message is the fixed
 * text of the code, never a provider message; winterCode is left out when
 * winter.web.error.includeCode is false.
 */
final class RunFailed extends ChatEvent {
    public function __construct(
        public readonly string $code,
        public readonly string $winterCode,
        public readonly string $message,
    ) {
    }

    public function type(): string {
        return 'run.failed';
    }

    public function toArray(): array {
        $out = ['code' => $this->code];
        if (ErrorCodeSettings::includeCode()) {
            $out['winterCode'] = $this->winterCode;
        }
        $out['message'] = $this->message;
        return $out;
    }
}
