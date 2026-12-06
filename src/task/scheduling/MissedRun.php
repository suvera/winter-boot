<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

/** What a cron (or onePodOnly fixed-rate) task does with a fire that starts too late. */
enum MissedRun: string {
    /** Drop missed fires; schedule the next one after now. */
    case SKIP = 'skip';
    /** Run once now (coalescing any number of missed fires), then continue. */
    case RUN_ONCE = 'runOnce';
}
