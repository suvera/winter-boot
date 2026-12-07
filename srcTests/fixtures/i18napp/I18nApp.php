<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\i18napp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture for I18nTest (doc 15 slice B2): translated error bodies. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\i18napp', __DIR__]]
)]
class I18nApp {
}
