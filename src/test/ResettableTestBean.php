<?php
declare(strict_types=1);

namespace dev\winterframework\test;

/** A test double that returns to its initial state between tests (WinterTestContext::resetTestBeans()). */
interface ResettableTestBean {
    public function reset(): void;
}
