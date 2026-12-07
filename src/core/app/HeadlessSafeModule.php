<?php
declare(strict_types=1);

namespace dev\winterframework\core\app;

/**
 * Marker for a module whose begin() does no I/O (no connections, files,
 * timers or processes). Only such modules are begun by a headless boot
 * (WinterHeadlessWebApplication); every other module runs init() only.
 */
interface HeadlessSafeModule extends WinterModule {
}
