<?php
declare(strict_types=1);

namespace dev\winterframework\ai\tool;

use dev\winterframework\ai\exception\ToolBindingException;

/**
 * Pure: our tool names allow "." and up to 128 characters; providers
 * accept [A-Za-z0-9_-] and sometimes fewer characters. Every other
 * character becomes "_"; a name over $maxLen is cut and gets "_" plus 8 hex
 * characters of its sha256. Two tools mapping to one name fail the binding.
 */
final class ToolNameMapper {
    private function __construct() {
    }

    public static function map(string $name, int $maxLen): string {
        $safe = (string)preg_replace('/[^A-Za-z0-9_-]/', '_', $name);
        if (strlen($safe) > $maxLen) {
            $safe = substr($safe, 0, $maxLen - 9) . '_' . substr(hash('sha256', $name), 0, 8);
        }
        return $safe;
    }

    /**
     * @param list<ToolCallback> $tools
     * @return array<string, ToolCallback> provider name => tool
     */
    public static function mapAll(array $tools, int $maxLen): array {
        $out = [];
        foreach ($tools as $tool) {
            $mapped = self::map($tool->getName(), $maxLen);
            if (isset($out[$mapped]) && $out[$mapped] !== $tool) {
                throw new ToolBindingException($tool->getName(), 'its provider name collides with "' . $out[$mapped]->getName() . '"');
            }
            $out[$mapped] = $tool;
        }
        return $out;
    }
}
