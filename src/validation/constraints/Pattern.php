<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\validation\ConstraintContext;
use dev\winterframework\exception\code\ValidError;

/**
 * Whole-value PCRE match (2.4+). The framework anchors the regex itself at
 * boot ("\A(?:body)\z"), so "$" before a trailing newline and a first
 * alternative matching a prefix never pass. Developer anchors are harmless.
 * Non-strings and PCRE failures (backtrack limit, invalid UTF-8 under /u)
 * are violations; null is valid. The default message never shows the regex.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
final class Pattern extends AbstractConstraint {

    private const BRACKETS = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'];

    private string $anchored;

    public function __construct(
        public string $regex,
        string $message = 'has an invalid format',
        array $groups = []
    ) {
        parent::__construct($message, $groups);
        $this->anchored = self::anchor($regex);
    }

    /** The compiled whole-value form of the regex. */
    public function getAnchoredRegex(): string {
        return $this->anchored;
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        return @preg_match($this->anchored, $value) === 1;
    }

    public function getCode(): string {
        return 'Pattern';
    }

    /**
     * Rewrites a delimited regex into "<d><verbs>\A(?:<body>)\z<d'><mods>"
     * and compiles it once.
     *
     * @throws InvalidSyntaxException when the regex is malformed or does not compile
     */
    public static function anchor(string $regex): string {
        $src = ltrim($regex, " \t\n\r\v\f");
        if ($src === '') {
            throw new InvalidSyntaxException('#[Pattern] regex is empty')
                ->withWinterErrorCode(ValidError::INVALID_PATTERN);
        }
        $open = $src[0];
        if (ctype_alnum($open) || $open === '\\') {
            throw new InvalidSyntaxException('#[Pattern] regex has an invalid delimiter')
                ->withWinterErrorCode(ValidError::INVALID_PATTERN);
        }
        $close = self::BRACKETS[$open] ?? $open;
        $end = strrpos($src, $close);
        if ($end === false || $end === 0) {
            throw new InvalidSyntaxException('#[Pattern] regex has no closing delimiter')
                ->withWinterErrorCode(ValidError::INVALID_PATTERN);
        }
        $body = substr($src, 1, $end - 1);
        $mods = substr($src, $end + 1);
        if ($mods !== '' && !ctype_alpha($mods)) {
            throw new InvalidSyntaxException('#[Pattern] regex has invalid modifiers')
                ->withWinterErrorCode(ValidError::INVALID_PATTERN);
        }
        if (str_contains($mods, 'e')) {
            throw new InvalidSyntaxException('#[Pattern] regex uses the removed /e modifier')
                ->withWinterErrorCode(ValidError::INVALID_PATTERN);
        }

        $verbs = '';
        if (preg_match('/^(?:\(\*[A-Z_]+(?:=\d+)?\))+/', $body, $m) === 1) {
            $verbs = $m[0];
            $body = substr($body, strlen($verbs));
        }
        // Under /x a trailing "# comment" would swallow the closing ")\z".
        $tail = str_contains($mods, 'x') ? "\n" : '';
        $anchored = $open . $verbs . '\A(?:' . $body . $tail . ')\z' . $close . $mods;

        $warning = '';
        set_error_handler(function (int $no, string $msg) use (&$warning): bool {
            $warning = $msg;
            return true;
        });
        try {
            $compiled = preg_match($anchored, '');
        } finally {
            restore_error_handler();
        }
        if ($compiled === false) {
            throw new InvalidSyntaxException('#[Pattern] regex does not compile: '
                . ($warning !== '' ? $warning : preg_last_error_msg()))
                ->withWinterErrorCode(ValidError::INVALID_PATTERN);
        }
        return $anchored;
    }
}
