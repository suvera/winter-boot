<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling\cron;

use dev\winterframework\exception\code\CronError;

/**
 * Cron grammar (doc 05 §6.2): 5 fields (minute first) or 6 (second first),
 * items "*", "?", "n", "a-b", "*\/s", "a-b/s", "n/s", month/day names, "L"
 * alone in day of month, and the @yearly..@hourly macros. Messages name the
 * field and the reason only, never the input.
 */
final class CronParser {
    public const int MAX_LENGTH = 256;

    private const array MACROS = [
        '@yearly' => '0 0 1 1 *', '@annually' => '0 0 1 1 *', '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0', '@daily' => '0 0 * * *', '@midnight' => '0 0 * * *', '@hourly' => '0 * * * *',
    ];

    /** [name, min, max, names] per 6-field position. */
    private const array FIELDS = [
        ['second', 0, 59, []],
        ['minute', 0, 59, []],
        ['hour', 0, 23, []],
        ['day of month', 1, 31, []],
        ['month', 1, 12, ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
            'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12]],
        ['day of week', 0, 7, ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6]],
    ];

    private function __construct() {
    }

    /** @return CronField[] six fields, second first; day of week 7 folded into 0 */
    public static function parse(string $expression): array {
        if (strlen($expression) > self::MAX_LENGTH) {
            throw new InvalidCronExpressionException('Invalid cron expression: longer than '
                . self::MAX_LENGTH . ' bytes');
        }
        $expr = trim($expression);
        if ($expr === '') {
            throw new InvalidCronExpressionException('Invalid cron expression: empty');
        }
        if ($expr[0] === '@') {
            $macro = strtolower($expr);
            if ($macro === '@reboot') {
                throw new InvalidCronExpressionException('Invalid cron expression: @reboot is not supported')
                    ->withWinterErrorCode(CronError::UNSUPPORTED_SYNTAX);
            }
            if (!isset(self::MACROS[$macro])) {
                throw new InvalidCronExpressionException('Invalid cron expression: unknown macro');
            }
            $expr = self::MACROS[$macro];
        }
        $parts = preg_split('/[ \t]+/', $expr) ?: [];
        $count = count($parts);
        if ($count !== 5 && $count !== 6) {
            throw new InvalidCronExpressionException('Invalid cron expression: expected 5 or 6 fields, got ' . $count);
        }
        if ($count === 5) {
            array_unshift($parts, '0');
        }
        $fields = [];
        foreach ($parts as $i => $text) {
            $fields[] = self::parseField(strtoupper($text), $i, $count === 5 ? $i : $i + 1);
        }
        return $fields;
    }

    private static function parseField(string $text, int $index, int $position): CronField {
        [$name, $min, $max, $names] = self::FIELDS[$index];
        $where = "field $position ($name)";
        if ($index === 3 && (str_contains($text, 'L') || str_contains($text, 'W'))) {
            if ($text === 'L') {
                return new CronField($text, [], false, true);
            }
            throw new InvalidCronExpressionException("Invalid cron expression: $where: W, LW and L-n are not supported")
                ->withWinterErrorCode(CronError::UNSUPPORTED_SYNTAX);
        }
        // Day names have no L, so any L (5L, L) or # in day of week is Quartz syntax.
        if ($index === 5 && (str_contains($text, '#') || str_contains($text, 'L'))) {
            throw new InvalidCronExpressionException("Invalid cron expression: $where: # and nL are not supported")
                ->withWinterErrorCode(CronError::UNSUPPORTED_SYNTAX);
        }
        $star = $text === '*' || $text === '?';
        if ($text === '?' && $index !== 3 && $index !== 5) {
            throw new InvalidCronExpressionException("Invalid cron expression: $where: ? is allowed only in day of month and day of week");
        }
        $values = [];
        foreach (explode(',', $text) as $item) {
            if ($item === '') {
                throw new InvalidCronExpressionException("Invalid cron expression: $where: empty item");
            }
            $step = 1;
            $range = $item;
            if (str_contains($item, '/')) {
                [$range, $stepText] = explode('/', $item, 2);
                if (!ctype_digit($stepText) || (int)$stepText === 0 || (int)$stepText > $max) {
                    throw new InvalidCronExpressionException("Invalid cron expression: $where: invalid step");
                }
                $step = (int)$stepText;
            }
            if ($range === '*' || $range === '?') {
                if ($range === '?' && ($index !== 3 && $index !== 5)) {
                    throw new InvalidCronExpressionException("Invalid cron expression: $where: ? is allowed only in day of month and day of week");
                }
                $lo = $min;
                $hi = $index === 5 ? 6 : $max;
            } else if (str_contains($range, '-')) {
                [$a, $b] = explode('-', $range, 2);
                $lo = self::value($a, $names, $min, $max, $where);
                $hi = self::value($b, $names, $min, $max, $where);
                if ($lo > $hi) {
                    throw new InvalidCronExpressionException("Invalid cron expression: $where: range start after end");
                }
            } else {
                $lo = self::value($range, $names, $min, $max, $where);
                $hi = str_contains($item, '/') ? ($index === 5 ? 6 : $max) : $lo;
            }
            for ($v = $lo; $v <= $hi; $v += $step) {
                $values[$index === 5 && $v === 7 ? 0 : $v] = true;
            }
        }
        $list = array_keys($values);
        sort($list);
        return new CronField($text, $list, $star);
    }

    /** @param array<string, int> $names */
    private static function value(string $v, array $names, int $min, int $max, string $where): int {
        if (isset($names[$v])) {
            return $names[$v];
        }
        if (!ctype_digit($v) || strlen($v) > 2) {
            throw new InvalidCronExpressionException("Invalid cron expression: $where: not a number or name");
        }
        $n = (int)$v;
        if ($n < $min || $n > $max) {
            throw new InvalidCronExpressionException("Invalid cron expression: $where: value out of range $min-$max");
        }
        return $n;
    }
}
