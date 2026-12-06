<?php
declare(strict_types=1);

namespace dev\winterframework\resilience;

/** Who shares a store's state (2.4+): one pod (all its workers) or the whole cluster. */
enum StoreScope: string {
    case POD = 'pod';
    case CLUSTER = 'cluster';
}
