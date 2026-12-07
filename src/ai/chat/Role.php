<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/** Author of a {@see Message} (2.4+). */
enum Role: string {
    case System = 'system';
    case User = 'user';
    case Assistant = 'assistant';
    /** Tool results of the previous assistant turn. */
    case Tool = 'tool';
}
