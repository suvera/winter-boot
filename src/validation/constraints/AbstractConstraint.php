<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use dev\winterframework\validation\Constraint;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\ValidError;

/**
 * Base class of constraint attributes: holds the message template and the
 * groups, and renders the {min}/{max}/{name} placeholders. A custom
 * constraint only implements isValid() and getCode().
 *
 * Instances are shared by every request: keep them stateless.
 */
abstract class AbstractConstraint implements Constraint {

    /** @param string[] $groups */
    public function __construct(
        protected string $message = '',
        protected array $groups = []
    ) {
        foreach ($groups as $group) {
            if (!is_string($group) || $group === '') {
                throw new WinterInvalidArgumentException('Constraint groups must be non-empty strings')
                    ->withWinterErrorCode(ValidError::INVALID_CONSTRAINT_DECLARATION);
            }
        }
    }

    public function getMessage(): string {
        return $this->message;
    }

    public function getGroups(): array {
        return $this->groups;
    }

    /**
     * Values for the {min}/{max} placeholders: the attribute's own
     * arguments, never the checked value.
     *
     * @return array<string, int|float|string>
     */
    public function getMessageParameters(): array {
        return [];
    }

    /** The template with {name}, {min} and {max} replaced; {value} or any other text stays as is. */
    public function renderMessage(string $name): string {
        return self::render($this->getMessage(), $name, $this->getMessageParameters());
    }

    /** @param array<string, int|float|string> $params */
    public static function render(string $template, string $name, array $params = []): string {
        $map = ['{name}' => $name];
        foreach ($params as $key => $value) {
            $map['{' . $key . '}'] = (string)$value;
        }
        return strtr($template, $map);
    }

    /** A range-style default message from two optional bounds. */
    protected static function boundsMessage(string $prefix, bool $hasMin, bool $hasMax, string $between, string $atLeast, string $atMost): string {
        if ($hasMin && $hasMax) {
            return $prefix . $between;
        }
        if ($hasMin) {
            return $prefix . $atLeast;
        }
        if ($hasMax) {
            return $prefix . $atMost;
        }
        return $prefix . $between;
    }
}
