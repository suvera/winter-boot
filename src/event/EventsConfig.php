<?php
declare(strict_types=1);

namespace dev\winterframework\event;

use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\exception\InvalidSyntaxException;

/**
 * winter.events.* (2.4+), validated once at boot; immutable. Error
 * messages name the key, never a value.
 */
final class EventsConfig {

    public const PREFIX = 'winter.events.';

    /** key => [type, default, min] */
    private const KEYS = [
        'outbox.enabled' => ['bool', false, null],
        'outbox.dataSource' => ['string', '', null],
        'outbox.table' => ['string', 'winter_event_publication', null],
        'outbox.maxPayloadBytes' => ['int', 262144, 1024],
        'outbox.requireTransaction' => ['bool', false, null],
        'outbox.maxAttempts' => ['int', 20, 1],
        'outbox.backoff.initialMs' => ['int', 1000, 1],
        'outbox.backoff.multiplier' => ['float', 2.0, 1.0],
        'outbox.backoff.maxMs' => ['int', 600000, 1],
        'outbox.claimTtlMs' => ['int', 60000, 5000],
        'outbox.retention.completedMs' => ['int', 604800000, 0],
        'relay.enabled' => ['bool', true, null],
        'relay.processes' => ['int', 1, 0],
        'relay.pollIntervalMs' => ['int', 1000, 50],
        'relay.batchSize' => ['int', 50, 1],
        'relay.maxConcurrency' => ['int', 8, 1],
    ];

    public function __construct(
        public readonly bool $outboxEnabled = false,
        public readonly string $dataSource = '',
        public readonly string $table = 'winter_event_publication',
        public readonly int $maxPayloadBytes = 262144,
        public readonly bool $requireTransaction = false,
        public readonly int $maxAttempts = 20,
        public readonly int $backoffInitialMs = 1000,
        public readonly float $backoffMultiplier = 2.0,
        public readonly int $backoffMaxMs = 600000,
        public readonly int $claimTtlMs = 60000,
        public readonly int $retentionCompletedMs = 604800000,
        public readonly bool $relayEnabled = true,
        public readonly int $relayProcesses = 1,
        public readonly int $pollIntervalMs = 1000,
        public readonly int $batchSize = 50,
        public readonly int $maxConcurrency = 8,
    ) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $table)) {
            throw self::invalid(self::PREFIX . 'outbox.table must be a table name (letters, digits, "_", one optional schema dot)');
        }
    }

    /** @throws InvalidSyntaxException WINTER-EVENT-0001 on any invalid key */
    public static function fromProperties(PropertyContext $p): self {
        $values = [];
        foreach ($p->getAll() as $key => $value) {
            if (str_starts_with((string)$key, self::PREFIX)) {
                self::flatten(substr((string)$key, strlen(self::PREFIX)), $value, $values);
            }
        }
        foreach (array_keys($values) as $key) {
            if (!isset(self::KEYS[$key])) {
                throw self::invalid(self::PREFIX . $key . ' is not a known key');
            }
        }
        $v = [];
        foreach (self::KEYS as $key => [$type, $default, $min]) {
            $v[$key] = self::value($values, $key, $type, $default, $min);
        }
        if ($v['outbox.backoff.maxMs'] < $v['outbox.backoff.initialMs']) {
            throw self::invalid(self::PREFIX . 'outbox.backoff.maxMs must not be below outbox.backoff.initialMs');
        }
        return new self(
            $v['outbox.enabled'], $v['outbox.dataSource'], $v['outbox.table'], $v['outbox.maxPayloadBytes'],
            $v['outbox.requireTransaction'], $v['outbox.maxAttempts'], $v['outbox.backoff.initialMs'],
            $v['outbox.backoff.multiplier'], $v['outbox.backoff.maxMs'], $v['outbox.claimTtlMs'],
            $v['outbox.retention.completedMs'], $v['relay.enabled'], $v['relay.processes'],
            $v['relay.pollIntervalMs'], $v['relay.batchSize'], $v['relay.maxConcurrency'],
        );
    }

    /** Delay before attempt n+1 after n failed attempts. */
    public function backoffMs(int $attempts): int {
        $delay = $this->backoffInitialMs * ($this->backoffMultiplier ** max(0, $attempts - 1));
        return (int)min($this->backoffMaxMs, $delay);
    }

    public static function invalid(string $message): InvalidSyntaxException {
        return new InvalidSyntaxException($message)->withWinterErrorCode(EventError::CONFIG_INVALID);
    }

    private static function flatten(string $key, mixed $value, array &$out): void {
        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            foreach ($value as $k => $child) {
                self::flatten($key . '.' . $k, $child, $out);
            }
            return;
        }
        $out[$key] = $value;
    }

    private static function value(array $values, string $key, string $type, mixed $default, mixed $min): mixed {
        if (!array_key_exists($key, $values) || $values[$key] === null) {
            return $default;
        }
        $raw = $values[$key];
        $at = self::PREFIX . $key;
        switch ($type) {
            case 'bool':
                if (!is_bool($raw)) {
                    throw self::invalid($at . ' must be true or false');
                }
                return $raw;
            case 'string':
                if (!is_string($raw)) {
                    throw self::invalid($at . ' must be a string');
                }
                return $raw;
            case 'int':
                if (!is_int($raw) && !(is_string($raw) && preg_match('/^-?\d+$/D', $raw))) {
                    throw self::invalid($at . ' must be an integer');
                }
                $raw = (int)$raw;
                break;
            default:
                if (!is_int($raw) && !is_float($raw) && !(is_string($raw) && is_numeric($raw))) {
                    throw self::invalid($at . ' must be a number');
                }
                $raw = (float)$raw;
        }
        if ($min !== null && $raw < $min) {
            throw self::invalid($at . ' must be at least ' . $min);
        }
        return $raw;
    }
}
