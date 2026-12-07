<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\core\app\WinterHeadlessWebApplication;
use dev\winterframework\web\client\RestTemplate;

/** Boots headless with winter.rest.api-version.* overrides (from RESTAV_PROPS) and reports the RestTemplate bean's inserter. */
final class ApiVersionRestMain {
    public static function main(string $app): array {
        $props = json_decode((string)getenv('RESTAV_PROPS'), true) ?: [];
        $boot = new WinterHeadlessWebApplication($props);
        $boot->run($app);
        $rest = $boot->getApplicationContext()->beanByClass(RestTemplate::class);
        $inserter = $rest->getApiVersionInserter();
        return [
            'insert' => $inserter?->getInsert(),
            'version' => $inserter?->getVersion(),
        ];
    }
}
