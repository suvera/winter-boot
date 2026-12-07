<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\validation\constraints\AbstractConstraint;
use dev\winterframework\validation\constraints\Email;
use dev\winterframework\validation\constraints\Length;
use dev\winterframework\validation\constraints\NotBlank;
use dev\winterframework\validation\constraints\NotEmpty;
use dev\winterframework\validation\constraints\NotNull;
use dev\winterframework\validation\constraints\Pattern;
use dev\winterframework\validation\constraints\Range;
use dev\winterframework\validation\constraints\Size;
use dev\winterframework\validation\meta\ClassConstraints;
use dev\winterframework\validation\meta\ConstraintMetadataRegistry;
use dev\winterframework\validation\meta\ParameterConstraints;
use Generator;
use Traversable;

/**
 * The default Validator (2.4+). Stateless apart from the metadata cache:
 * every call keeps its state in its own ValidationRun.
 *
 * Phases: PHASE_BUILTIN checks only the eight built-in constraints,
 * PHASE_CUSTOM only application constraints, PHASE_ALL both. #[Valid]
 * cascades are walked in every phase.
 */
class DefaultValidator implements Validator {
    use Wlf4p;

    const PHASE_ALL = 'all';
    const PHASE_BUILTIN = 'builtin';
    const PHASE_CUSTOM = 'custom';

    const DEFAULT_MAX_ERRORS = 50;
    const DEFAULT_MAX_DEPTH = 16;
    const DEFAULT_MAX_ELEMENTS = 10000;

    /** The built-in constraints: final classes, so no subclass can pass as one. */
    const BUILTIN_CLASSES = [
        NotNull::class, NotBlank::class, NotEmpty::class, Length::class,
        Size::class, Range::class, Email::class, Pattern::class,
    ];

    /** The documented built-in code set (client contract and metric label). */
    const BUILTIN_CODES = [
        'NotNull', 'NotBlank', 'NotEmpty', 'Length', 'Size', 'Range', 'Email', 'Pattern',
        'Valid.depth', 'Valid.size',
    ];

    public function __construct(
        private ?ApplicationContext $appCtx = null,
        private int $maxErrors = self::DEFAULT_MAX_ERRORS,
        private int $maxDepth = self::DEFAULT_MAX_DEPTH,
        private int $maxElements = self::DEFAULT_MAX_ELEMENTS
    ) {
        $this->maxErrors = max(1, $this->maxErrors);
        $this->maxDepth = max(0, $this->maxDepth);
        $this->maxElements = max(0, $this->maxElements);
    }

    /** From winter.web.validation.{maxErrors,maxDepth,maxElements}. */
    public static function fromProperties(?ApplicationContext $appCtx, PropertyContext $props): self {
        return new self(
            $appCtx,
            $props->getInt('winter.web.validation.maxErrors', self::DEFAULT_MAX_ERRORS),
            $props->getInt('winter.web.validation.maxDepth', self::DEFAULT_MAX_DEPTH),
            $props->getInt('winter.web.validation.maxElements', self::DEFAULT_MAX_ELEMENTS)
        );
    }

    public static function isBuiltin(Constraint $c): bool {
        return in_array($c::class, self::BUILTIN_CLASSES, true);
    }

    public function validate(object $object, array $groups = [], string $in = 'body'): array {
        return $this->validateObjectRun($object, $groups, $in, self::PHASE_ALL)->getViolations();
    }

    public function assertValid(object $object, array $groups = []): void {
        $run = $this->validateObjectRun($object, $groups, 'body', self::PHASE_ALL);
        if ($run->hasViolations()) {
            throw $run->exception();
        }
    }

    /** @param string[] $groups */
    public function validateObjectRun(object $object, array $groups, string $in, string $phase): ValidationRun {
        $run = $this->newRun($object, $groups, $phase);
        $this->walkObject($run, $object, '', $in, 0);
        return $run;
    }

    /**
     * Checks method parameters in the given order.
     *
     * @param ParameterConstraints[] $params
     * @param array<string, mixed> $args bound values by PHP parameter name; a missing key reads as null
     * @param string[] $groups
     */
    public function validateParameters(array $params, array $args, array $groups, string $phase): ValidationRun {
        $run = $this->newRun($args, $groups, $phase);
        foreach ($params as $p) {
            if ($run->isFull()) {
                break;
            }
            $value = $args[$p->variableName] ?? null;
            $this->check($run, $p->constraints, $value, null, $p->name, $p->in);
            if ($value === null) {
                continue;
            }
            if ($p->isBody && is_object($value)) {
                // The body itself: its properties are reported without a prefix.
                $this->walkObject($run, $value, '', $p->in, 0);
            } else if ($p->cascade) {
                $this->cascade($run, $value, $p->name, $p->in, 0);
            }
        }
        return $run;
    }

    private function newRun(mixed $root, array $groups, string $phase): ValidationRun {
        return new ValidationRun($root, Groups::orDefault($groups), $phase, $this->maxErrors, $this->maxDepth, $this->maxElements);
    }

    private function walkObject(ValidationRun $run, object $object, string $prefix, string $in, int $depth): void {
        if (!$run->visit($object)) {
            return;
        }
        $meta = ConstraintMetadataRegistry::forClass($object::class);
        if ($meta === null) {
            return;
        }
        $this->walkProperties($run, $meta, $object, $prefix, $in, $depth);
    }

    private function walkProperties(ValidationRun $run, ClassConstraints $meta, object $object, string $prefix, string $in, int $depth): void {
        foreach ($meta->properties as $prop) {
            if ($run->isFull()) {
                return;
            }
            $ref = $prop->property;
            $value = $ref->isInitialized($object) ? $ref->getValue($object) : null;
            $path = $prefix === '' ? $prop->externalName : $prefix . '.' . $prop->externalName;
            $this->check($run, $prop->constraints, $value, $object, $path, $in);
            if ($prop->cascade && $value !== null) {
                $this->cascade($run, $value, $path, $in, $depth);
            }
        }
    }

    /** Descends into an object or each object element of a list. */
    private function cascade(ValidationRun $run, mixed $value, string $path, string $in, int $depth): void {
        if ($depth + 1 > $run->maxDepth) {
            $run->add(new ConstraintViolation($path, $in, 'Valid.depth', 'nesting is too deep to validate'));
            return;
        }
        if (is_array($value) || ($value instanceof Traversable && !$value instanceof Generator)) {
            $isList = !is_array($value) || array_is_list($value);
            $i = 0;
            foreach ($value as $key => $element) {
                if ($run->isFull()) {
                    return;
                }
                if (!$run->countElement()) {
                    if ($run->isSizeExceeded() && !$this->sizeReported($run)) {
                        $run->add(new ConstraintViolation($path, $in, 'Valid.size', 'too many elements to validate'));
                    }
                    return;
                }
                // Indices are our own positions; client-chosen map keys never appear.
                $segment = ($isList && $key === $i) ? '[' . $i . ']' : '[*]';
                $i++;
                if (is_object($element)) {
                    $this->walkObject($run, $element, $path . $segment, $in, $depth + 1);
                }
            }
            return;
        }
        if (is_object($value)) {
            $this->walkObject($run, $value, $path, $in, $depth + 1);
        }
    }

    private function sizeReported(ValidationRun $run): bool {
        foreach ($run->getViolations() as $v) {
            if ($v->code === 'Valid.size') {
                return true;
            }
        }
        return false;
    }

    /**
     * 2.4+: the bundle key and args of a violation message: "{some.key}" as
     * the whole message is that key; a built-in default message is
     * "constraint.<Code>"; any other own message is never translated.
     *
     * @return array{0: ?string, 1: array<string, string|int|float>}
     */
    public static function messageKey(Constraint $c, string $path): array {
        $args = ['name' => $path] + ($c instanceof AbstractConstraint ? $c->getMessageParameters() : []);
        if (preg_match('/^\{([A-Za-z0-9][A-Za-z0-9._-]{0,127})\}$/D', $c->getMessage(), $m) === 1) {
            return [$m[1], $args];
        }
        if ($c instanceof AbstractConstraint && $c->hasDefaultMessage()) {
            return ['constraint.' . $c->getCode() . $c->getMessageVariant(), $args];
        }
        return [null, $args];
    }

    /** @param Constraint[] $constraints */
    private function check(ValidationRun $run, array $constraints, mixed $value, ?object $owner, string $path, string $in): void {
        foreach ($constraints as $c) {
            if ($run->isFull()) {
                return;
            }
            if (!$this->inPhase($c, $run->phase) || !self::inGroups($c, $run->groups)) {
                continue;
            }
            $ctx = new ConstraintContext($this->appCtx, $run->root, $owner, $path);
            if ($c->isValid($value, $ctx)) {
                continue;
            }
            if ($c instanceof Pattern && preg_last_error() !== PREG_NO_ERROR) {
                self::logDebug('Pattern check failed with a PCRE error at ' . self::sanitize($path));
            }
            $message = $c instanceof AbstractConstraint
                ? $c->renderMessage($path)
                : AbstractConstraint::render($c->getMessage(), $path);
            [$key, $args] = self::messageKey($c, $path);
            $run->add(new ConstraintViolation($path, $in, $c->getCode(), $message, $key, $args));
        }
    }

    private function inPhase(Constraint $c, string $phase): bool {
        return match ($phase) {
            self::PHASE_BUILTIN => self::isBuiltin($c),
            self::PHASE_CUSTOM => !self::isBuiltin($c),
            default => true,
        };
    }

    /** @param string[] $selected */
    private static function inGroups(Constraint $c, array $selected): bool {
        return array_intersect(Groups::orDefault($c->getGroups()), $selected) !== [];
    }

    /**
     * One log-safe summary: "N violation(s) [field:code, ...]", at most ten
     * entries, control characters stripped. Never values.
     *
     * @param ConstraintViolation[] $violations
     */
    public static function summarize(array $violations): string {
        $parts = [];
        foreach (array_slice($violations, 0, 10) as $v) {
            $parts[] = self::sanitize($v->field) . ':' . $v->code;
        }
        return count($violations) . ' violation(s) [' . implode(', ', $parts) . ']';
    }

    private static function sanitize(string $s): string {
        $s = (string)preg_replace('/[\x00-\x1F\x7F]+/', '', $s);
        return strlen($s) > 256 ? substr($s, 0, 256) : $s;
    }
}
