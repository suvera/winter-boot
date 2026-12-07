<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;

/**
 * The model declined (Anthropic stop_reason "refusal", OpenAI
 * finish_reason "content_filter"): 422, client-visible. Tools of a refused
 * turn never run. getCategory() is the provider's category, when it sent one.
 */
class AiRefusalException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::REFUSAL;

    public function __construct(private readonly ?string $category = null) {
        parent::__construct('refusal', 422);
    }

    public function getCategory(): ?string {
        return $this->category;
    }
}
