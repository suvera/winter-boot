<?php
declare(strict_types=1);

namespace dev\winterframework\test;

use dev\winterframework\core\app\WinterHeadlessWebApplication;
use dev\winterframework\core\context\ApplicationContextData;

/**
 * @internal Boot runner of WinterTestApplication: the full boot sequence
 * (modules begun, eager beans, #[OnApplicationReady]) without a server, with
 * the test-doubles gate open. The only code that opens that gate.
 */
final class WinterTestRunner extends WinterHeadlessWebApplication {

    /**
     * @param array<string, object> $beans
     * @param array<string, mixed> $properties
     */
    public function __construct(private readonly array $beans, array $properties) {
        parent::__construct($properties);
    }

    protected function isHeadlessBoot(): bool {
        return false;
    }

    protected function onApplicationContextData(ApplicationContextData $data): void {
        $data->enableTestDoubles();
        $data->setTestBeanOverrides($this->beans);
    }

    /** Modules register beans in init(): re-point the replaced types after them. */
    protected function loadModules() {
        parent::loadModules();
        $this->applicationContext->applyTestBeanOverrides();
    }

    public function getContextData(): ApplicationContextData {
        return $this->appCtxData;
    }
}
