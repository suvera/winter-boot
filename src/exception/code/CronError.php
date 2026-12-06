<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CRON: Cron scheduling and #[Scheduled] (doc 05). Numbers are never reused or renumbered. */
enum CronError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                 = 'WINTER-CRON-0000';
    case INVALID_EXPRESSION           = 'WINTER-CRON-0001';
    case UNSUPPORTED_SYNTAX           = 'WINTER-CRON-0002';
    case NEVER_FIRES                  = 'WINTER-CRON-0003';
    case INVALID_TRIGGER              = 'WINTER-CRON-0004';
    case INVALID_ZONE                 = 'WINTER-CRON-0005';
    case INVALID_ONE_POD_ONLY         = 'WINTER-CRON-0006';
    case LOCK_MANAGER_NOT_BEAN        = 'WINTER-CRON-0007';
    case LOCK_MANAGER_NOT_DISTRIBUTED = 'WINTER-CRON-0008';
    case QUEUE_CAPACITY_EXCEEDED      = 'WINTER-CRON-0009';
    case SWOOLE_REQUIRED              = 'WINTER-CRON-0010';
    case INVALID_FIXED_TIMING         = 'WINTER-CRON-0011';
    case SCHEDULER_TABLE_MISSING      = 'WINTER-CRON-0012';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified scheduling error',
            self::INVALID_EXPRESSION => 'Invalid cron expression',
            self::UNSUPPORTED_SYNTAX => 'Unsupported cron syntax',
            self::NEVER_FIRES => 'The cron expression never fires',
            self::INVALID_TRIGGER => 'Invalid #[Scheduled] trigger',
            self::INVALID_ZONE => 'Invalid #[Scheduled] time zone',
            self::INVALID_ONE_POD_ONLY => 'Invalid #[Scheduled] onePodOnly settings',
            self::LOCK_MANAGER_NOT_BEAN => 'The onePodOnly lock manager is not a bean',
            self::LOCK_MANAGER_NOT_DISTRIBUTED => 'The onePodOnly lock manager is not distributed',
            self::QUEUE_CAPACITY_EXCEEDED => 'Too many scheduled tasks for the scheduling queue capacity',
            self::SWOOLE_REQUIRED => '#[Scheduled] requires the swoole extension',
            self::INVALID_FIXED_TIMING => 'Invalid #[Scheduled] fixed timing',
            self::SCHEDULER_TABLE_MISSING => 'No shared table for the scheduler process',
        };
    }
}
