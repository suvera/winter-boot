<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\schedapp;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\pdbc\datasource\DataSourceConfig;
use dev\winterframework\pdbc\lock\PdoLockManager;
use dev\winterframework\pdbc\pdo\PdoDataSource;
use dev\winterframework\stereotype\Bean;
use dev\winterframework\stereotype\Configuration;
use dev\winterframework\util\concurrent\LockManager;

#[Configuration]
class SchedFixtureConfig {
    /** A distributed lock manager on the SQLite file named by winter.schedtest.lockdb. */
    #[Bean('schedLockManager')]
    public function schedLockManager(ApplicationContext $ctx): LockManager {
        $config = new DataSourceConfig();
        $config->setName('schedlock');
        $config->setUrl('sqlite:' . $ctx->getPropertyStr('winter.schedtest.lockdb'));
        return new PdoLockManager(new PdoDataSource($config));
    }
}
