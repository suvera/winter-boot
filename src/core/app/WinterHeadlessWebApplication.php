<?php
declare(strict_types=1);

namespace dev\winterframework\core\app;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\context\WinterPropertyContext;
use dev\winterframework\core\context\WinterWebContext;
use dev\winterframework\io\timer\IdleCheckRegistry;

/**
 * 2.4+: builds the full application context (beans, routes, attributes)
 * without serving, for tools that read it: an export, a code generator, a
 * test. run() returns once the context is built.
 *
 * In headless mode (the default) the boot must succeed with no database,
 * cache or broker reachable:
 *  - module init() runs, begin() runs only for a HeadlessSafeModule;
 *  - eager: true is ignored, so only the beans the tool touches are built;
 *  - rate-limit stores and HTTP client groups are not built;
 *  - #[OnApplicationReady] beans do not run, no server, no idle timer;
 *  - test doubles stay disabled.
 */
class WinterHeadlessWebApplication extends WinterWebApplication {

    /** @param array<string, mixed> $properties single property overrides (flat keys, used as given) */
    public function __construct(private readonly array $properties = []) {
        parent::__construct();
    }

    protected function customizePropertyContext(WinterPropertyContext $propertyCtx): void {
        foreach ($this->properties as $key => $value) {
            $propertyCtx->set((string)$key, $value);
        }
    }

    /** False keeps the full boot sequence (module begin(), eager beans) without a server. */
    protected function isHeadlessBoot(): bool {
        return true;
    }

    protected function onApplicationContextData(ApplicationContextData $data): void {
        if ($this->isHeadlessBoot()) {
            $data->setHeadless(true);
            $data->getBootConfig()->eager = false;
        }
    }

    protected function runBootApp(): void {
        $this->webContext = new WinterWebContext($this->appCtxData, $this->applicationContext);
        $this->beginModules();
        $this->webContext->buildOpenApiDocuments();
        if (!$this->isHeadlessBoot()) {
            $this->onApplicationReady();
        }
        // A pending Swoole timer would keep the process alive after the tool ends.
        $this->applicationContext->beanByClass(IdleCheckRegistry::class)->disableTimer();
    }

    protected function beginModules(): void {
        if (!$this->isHeadlessBoot()) {
            parent::beginModules();
            return;
        }
        foreach ($this->applicationContext->getModules() as $moduleName) {
            $module = $this->applicationContext->beanByClass($moduleName);
            if ($module instanceof HeadlessSafeModule) {
                $module->begin($this->applicationContext, $this->appCtxData);
            } else {
                self::logDebug('Headless boot: begin() of module ' . $moduleName . ' skipped');
            }
        }
    }

    public function getWebContext(): WinterWebContext {
        return $this->webContext;
    }

    public function getContextData(): ApplicationContextData {
        return $this->appCtxData;
    }

    public function getApplicationContext(): ApplicationContext {
        return $this->applicationContext;
    }
}
