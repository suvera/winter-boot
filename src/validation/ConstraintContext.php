<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\code\ValidError;

/**
 * Per-check context handed to Constraint::isValid(). A new instance per
 * check; never store it.
 */
final class ConstraintContext {

    public function __construct(
        private ?ApplicationContext $applicationContext,
        private mixed $root,
        private ?object $owner,
        private string $path
    ) {
    }

    public function getApplicationContext(): ApplicationContext {
        if ($this->applicationContext === null) {
            throw new WinterLogicException('No ApplicationContext is available to this validation')
                ->withWinterErrorCode(ValidError::NO_CONTEXT);
        }
        return $this->applicationContext;
    }

    /** The top-level object or the method arguments (name => value) being validated. */
    public function getRoot(): mixed {
        return $this->root;
    }

    /** The object owning the property being checked (null for parameters). */
    public function getOwner(): ?object {
        return $this->owner;
    }

    /** Dotted path, e.g. "items[2].sku". */
    public function getPath(): string {
        return $this->path;
    }
}
