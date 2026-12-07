<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

enum RunStatus: string {
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Failed = 'failed';
}
