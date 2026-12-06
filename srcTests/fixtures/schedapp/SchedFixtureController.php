<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\schedapp;

use dev\winterframework\core\context\WinterServer;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\RestController;

#[RestController]
class SchedFixtureController {
    #[Autowired]
    private WinterServer $server;

    /** Worker-initiated stop (WinterServer::shutdown() → killAll()), as an admin stop endpoint does. */
    #[GetMapping(path: '/sched/shutdown')]
    public function shutdown(): string {
        go(fn() => $this->server->shutdown('fixture stop'));
        return 'stopping';
    }
}
