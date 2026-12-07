<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

/** What the listeners saw, in order (per process). */
final class Journal {
    public static array $lines = [];
    public static int $failMail = 0;
}
