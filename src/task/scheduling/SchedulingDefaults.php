<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

use DateTimeZone;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\CronError;
use Throwable;

/** winter.task.scheduling.* defaults (2.4+), read once in the master at boot. */
final class SchedulingDefaults {
    public const string PREFIX = 'winter.task.scheduling.';

    public function __construct(
        public readonly string $zone = 'UTC',
        public readonly int $misfireGraceSeconds = 60,
        public readonly int $shutdownGraceSeconds = 2,
        public readonly string $lockManager = '',
        public readonly int $lockAtMostFor = 600,
        public readonly ?int $lockAtLeastFor = null,
        public readonly bool $heartbeat = true,
        public readonly int $maxWaitTime = 3,
    ) {
    }

    /** @param int $maxWaitTime the server's max_wait_time (bounds the default shutdown grace) */
    public static function fromProperties(PropertyContext $p, int $maxWaitTime = 3): self {
        $zone = $p->has(self::PREFIX . 'zone') ? trim($p->getStr(self::PREFIX . 'zone')) : '';
        if ($zone === '') {
            $zone = date_default_timezone_get() ?: 'UTC';
        }
        self::zone($zone, 'winter.task.scheduling.zone');

        $atLeast = null;
        if ($p->has(self::PREFIX . 'lock.atLeastFor')) {
            $raw = trim($p->getStr(self::PREFIX . 'lock.atLeastFor'));
            if ($raw !== '' && strtolower($raw) !== 'auto') {
                if (!preg_match('/^\d{1,9}$/', $raw)) {
                    throw new AnnotationException('winter.task.scheduling.lock.atLeastFor must be "auto" or seconds >= 0')
                        ->withWinterErrorCode(CronError::INVALID_ONE_POD_ONLY);
                }
                $atLeast = (int)$raw;
            }
        }
        return new self(
            zone: $zone,
            misfireGraceSeconds: max(0, self::int($p, 'misfireGraceSeconds', 60)),
            shutdownGraceSeconds: max(0, self::int($p, 'shutdownGraceSeconds', self::defaultShutdownGrace($maxWaitTime))),
            lockManager: $p->has(self::PREFIX . 'lock.manager') ? trim($p->getStr(self::PREFIX . 'lock.manager')) : '',
            lockAtMostFor: self::int($p, 'lock.atMostFor', 600),
            lockAtLeastFor: $atLeast,
            heartbeat: $p->has(self::PREFIX . 'lock.heartbeat') ? $p->getBool(self::PREFIX . 'lock.heartbeat') : true,
            maxWaitTime: $maxWaitTime,
        );
    }

    /**
     * A SIGTERM reaches the scheduler process only after the HTTP workers
     * stopped, and Swoole SIGKILLs it about max_wait_time later (probed on
     * Swoole 6.2), so the default drain ends a second before that.
     */
    public static function defaultShutdownGrace(int $maxWaitTime): int {
        return max(1, $maxWaitTime - 1);
    }

    private static function int(PropertyContext $p, string $key, int $default): int {
        return $p->has(self::PREFIX . $key) ? $p->getInt(self::PREFIX . $key) : $default;
    }

    /** A validated IANA zone; the message names where it came from, not the value. */
    public static function zone(string $zone, string $where): DateTimeZone {
        if ($zone === 'UTC' || in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            try {
                return new DateTimeZone($zone);
            } catch (Throwable) {
                // refused below
            }
        }
        throw new AnnotationException("$where is not a valid IANA time zone identifier")
            ->withWinterErrorCode(CronError::INVALID_ZONE);
    }
}
