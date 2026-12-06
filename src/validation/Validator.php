<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

/**
 * Validates objects against their constraint attributes. An internal bean
 * (DefaultValidator), autowirable; configured from winter.web.validation.*.
 */
interface Validator {
    /**
     * @param string[] $groups groups to check; [] = Groups::DEFAULT
     * @return ConstraintViolation[] empty when valid
     */
    public function validate(object $object, array $groups = [], string $in = 'body'): array;

    /**
     * @param string[] $groups
     * @throws ConstraintViolationException when invalid
     */
    public function assertValid(object $object, array $groups = []): void;
}
