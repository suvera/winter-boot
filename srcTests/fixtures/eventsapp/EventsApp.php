<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

use dev\winterframework\stereotype\txn\EnableTransactionManagement;
use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture for EventsTest (doc 11): listeners, the outbox and the relay on sqlite. */
#[EnableTransactionManagement]
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\eventsapp', __DIR__]]
)]
class EventsApp {
}
