<?php
declare(strict_types=1);

namespace dev\winterframework\test;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\WinterWebContext;

/** The application context booted by WinterTestApplication, shared by every test of the process. */
final class WinterTestContext {

    /**
     * @param list<class-string> $testBeanClasses #[TestBean] classes in scan order
     * @param array<string, object> $beans boot(beans:) instances
     */
    public function __construct(
        private readonly ApplicationContext $applicationContext,
        private readonly WinterWebContext $webContext,
        private readonly array $testBeanClasses,
        private readonly array $beans,
    ) {
    }

    public function getApplicationContext(): ApplicationContext {
        return $this->applicationContext;
    }

    /** Routes and the dispatcher, for tests that dispatch requests in-process. */
    public function getWebContext(): WinterWebContext {
        return $this->webContext;
    }

    /**
     * Calls reset() on every #[TestBean] and boot(beans:) instance that
     * implements ResettableTestBean: #[TestBean] classes first, in scan
     * order, then boot(beans:) in the order given.
     */
    public function resetTestBeans(): void {
        $done = [];
        foreach ($this->testBeanClasses as $class) {
            $bean = $this->applicationContext->beanByClass($class);
            if ($bean instanceof ResettableTestBean && !isset($done[spl_object_id($bean)])) {
                $done[spl_object_id($bean)] = true;
                $bean->reset();
            }
        }
        foreach ($this->beans as $bean) {
            if ($bean instanceof ResettableTestBean && !isset($done[spl_object_id($bean)])) {
                $done[spl_object_id($bean)] = true;
                $bean->reset();
            }
        }
    }
}
