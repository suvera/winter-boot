<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\core\app\WinterHeadlessWebApplication;
use dev\winterframework\core\context\ApplicationContextData;

/** A boot that hands over bean overrides without opening the test-doubles gate. */
final class GateClosedMain {
    public static function main(string $app): array {
        $boot = new class extends WinterHeadlessWebApplication {
            protected function onApplicationContextData(ApplicationContextData $data): void {
                parent::onApplicationContextData($data);
                $data->setTestBeanOverrides([EagerProbe::class => new EagerProbe()]);
            }
        };
        $boot->run($app);
        return ['booted' => true];
    }
}
