<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

/** Validation groups. A constraint with no groups belongs to DEFAULT. */
final class Groups {
    const DEFAULT = 'Default';

    /**
     * @param string[] $groups
     * @return string[] $groups, or [DEFAULT] when empty
     */
    public static function orDefault(array $groups): array {
        return $groups === [] ? [self::DEFAULT] : array_values($groups);
    }
}
