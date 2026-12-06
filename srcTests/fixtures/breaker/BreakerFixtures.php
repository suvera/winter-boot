<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Breaker;

use dev\winterframework\resilience\stereotype\CircuitBreaker;
use dev\winterframework\stereotype\RestController;

class BreakerConflictFixture {
    #[CircuitBreaker(name: 'shared', minimumCalls: 5)]
    public function a(): void {
    }

    #[CircuitBreaker(name: 'shared', minimumCalls: 6)]
    public function b(): void {
    }
}

class BreakerManyFixture {
    #[CircuitBreaker(name: 'one')]
    public function a(): void {
    }

    #[CircuitBreaker(name: 'two')]
    public function b(): void {
    }
}

abstract class BreakerBase {
    #[CircuitBreaker(name: 'inherited')]
    public function call(): void {
    }
}

#[RestController]
class BreakerInheritingController extends BreakerBase {
}

class BreakerBadFallbackFixture {
    #[CircuitBreaker(name: 'bad', fallbackMethod: 'fb')]
    public function call(int $id): string {
        return '';
    }

    public function fb(\Throwable $e, string $id): string {
        return '';
    }
}

class BreakerLazyFixture {
    #[CircuitBreaker(name: 'lazy')]
    public function rows(): \Generator {
        yield 1;
    }
}

#[RestController]
class BreakerOnController {
    #[CircuitBreaker(name: 'ctl')]
    public function call(): void {
    }
}
