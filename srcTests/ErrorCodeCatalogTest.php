<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/error-codes/ErrorCodeFixtures.php';

use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\code\AppError;
use dev\winterframework\exception\code\ErrorArea;
use dev\winterframework\exception\code\ErrorCatalogBootstrap;
use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodeCatalog;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\RetryError;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\exception\ModuleException;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\test\error\ErrorCodeAssert;
use winterBootTests\Fixtures\ErrorCodes\AuditIdFixtureError;
use winterBootTests\Fixtures\ErrorCodes\DuplicateFixtureError;
use winterBootTests\Fixtures\ErrorCodes\RedisFixtureError;
use winterBootTests\Fixtures\ErrorCodes\ShopError;
use winterBootTests\Fixtures\ErrorCodes\WinterPrefixFixtureError;
use winterBootTests\Support\TestCase;

/** Doc 15 slice A: the error-code catalog and the core enums. */
final class ErrorCodeCatalogTest extends TestCase {

    /** @return ErrorCode[] */
    private static function coreCases(): array {
        $out = [];
        foreach (array_keys(ErrorArea::CORE_ENUMS) as $enum) {
            foreach ($enum::cases() as $c) {
                $out[] = $c;
            }
        }
        return $out;
    }

    public function testEveryCoreCodeMatchesFormat(): void {
        foreach (self::coreCases() as $c) {
            $this->assertTrue(ErrorCodes::isFrameworkCode($c->value), $c->value);
            $this->assertTrue(isset(ErrorArea::RESERVED[ErrorCodes::areaOf($c->value)]), $c->value);
        }
        $this->assertSame([], ErrorCodeAssert::catalogProblems(
            array_keys(ErrorArea::CORE_ENUMS),
            array_values(ErrorArea::CORE_ENUMS)
        ));
    }

    public function testCoreEnumsRegisteredAtCatalogCreation(): void {
        $cat = new ErrorCodeCatalog();
        $this->assertSame(count(self::coreCases()), count($cat->all()));
        $this->assertSame(WebError::NOT_FOUND, $cat->get('WINTER-WEB-0001'));
        $this->assertSame(RetryError::CONCURRENCY_LIMIT, $cat->get('WINTER-RETRY-0002'));
        $this->assertFalse($cat->isFrozen());
    }

    public function testAppEnumFoundByErrorCodesMarker(): void {
        $scanner = ClassResourceScanner::getDefaultScanner();
        $res = $scanner->scanClass(ShopError::class, $scanner->getDefaultStereoTypes());
        $this->assertTrue($res->getAttribute(\dev\winterframework\stereotype\ErrorCodes::class) !== null, 'marker kept');
        $cat = new ErrorCodeCatalog();
        ErrorCatalogBootstrap::finish($cat, ClassResources::ofValues($res));
        $this->assertSame(ShopError::ORDER_NOT_FOUND, $cat->get('SHOP-ORDER-0001'));
        $this->assertSame(['SHOP'], ErrorCatalogBootstrap::areasOf(ShopError::class));
    }

    public function testFreezeAfterModulesBeforeServer(): void {
        $cat = new ErrorCodeCatalog();
        // 11.2: a module's init() registers its own area.
        $cat->register(RedisFixtureError::class, ['REDIS']);
        $this->assertTrue($cat->has('WINTER-REDIS-0001'));
        // 11.4a: application enums, then freeze.
        ErrorCatalogBootstrap::finish($cat, ClassResources::ofValues());
        $this->assertTrue($cat->isFrozen());
        $this->assertThrows(WinterLogicException::class, fn() => $cat->register(ShopError::class, ['SHOP']));
        $this->assertThrows(\LogicException::class, fn() => $cat->register(ShopError::class, ['SHOP']), 'still a LogicException');
    }

    public function testOnlyResilienceOrVisibleCodes5xxPublic(): void {
        $visible = [];
        foreach (self::coreCases() as $c) {
            if ($c->isClientVisible()) {
                $visible[] = $c->value;
                $this->assertSame(0, preg_match('/\{/', $c->template()), $c->value . ' template is generic');
            }
        }
        // The deliberate client-actionable rejections (doc 15 §6.3): concurrency limit, rate limit (429)
        // and the rate-limit store, circuit breaker and load-shedding 503s (doc 07 §6.8); the AI provider's
        // "busy, try later" 503s, a model refusal (422) and the run token budget (429) (doc 13 §6.3).
        $this->assertSame(['WINTER-RETRY-0002', 'WINTER-RATE-0001', 'WINTER-RATE-0002', 'WINTER-RATE-0003',
            'WINTER-RATE-0004', 'WINTER-AI-0001', 'WINTER-AI-0002', 'WINTER-AI-0003', 'WINTER-AI-0020',
            'WINTER-AI-0030'], $visible);
    }

    public function testCodesUniqueAcrossAllCoreEnums(): void {
        $values = array_map(fn(ErrorCode $c) => $c->value, self::coreCases());
        $this->assertSame(count($values), count(array_unique($values)));
        // register() reads every ->value, so a second core-like enum with a
        // used code fails.
        $this->assertThrows(ModuleException::class, fn() => (new ErrorCodeCatalog())->register(DuplicateFixtureError::class, ['WEB']));
    }

    public function testAreaOfCodeMatchesEnumArea(): void {
        foreach (ErrorArea::CORE_ENUMS as $enum => $area) {
            foreach ($enum::cases() as $c) {
                $this->assertSame($area, ErrorCodes::areaOf($c->value), $c->value);
            }
        }
        $this->assertSame('SHOP', ErrorCodes::areaOf('SHOP-ORDER-0001'));
    }

    public function testNoCodeOrBundleKeyLooksLikeAuditId(): void {
        foreach (self::coreCases() as $c) {
            $this->assertSame(0, preg_match('/^WB-/', $c->value), $c->value);
        }
        $this->assertThrows(ModuleException::class, fn() => (new ErrorCodeCatalog())->register(AuditIdFixtureError::class, ['WB']));
    }

    public function testEveryAreaHasUnclassifiedZeroCase(): void {
        foreach (array_keys(ErrorArea::CORE_ENUMS) as $enum) {
            $zero = array_filter($enum::cases(), fn(ErrorCode $c) => str_ends_with($c->value, '-0000'));
            $this->assertSame(1, count($zero), $enum);
        }
        $this->assertSame('WINTER-APP-0000', AppError::UNCODED->value);
    }

    public function testWeb0500IsInternal(): void {
        $this->assertSame(WebError::INTERNAL, WebError::from('WINTER-WEB-0500'));
        $this->assertSame('Internal Server Error', WebError::INTERNAL->template());
        $this->assertFalse(WebError::INTERNAL->isClientVisible());
    }

    public function testTemplatesHaveWellFormedPlaceholders(): void {
        foreach (self::coreCases() as $c) {
            $bare = (string)preg_replace('/\{[A-Za-z][A-Za-z0-9_]*\}/', '', $c->template());
            $this->assertFalse(str_contains($bare, '{') || str_contains($bare, '}'), $c->value);
            $this->assertTrue(trim($c->template()) !== '', $c->value);
        }
        $this->assertSame('Required parameter "{name}" is missing', WebError::PARAM_MISSING->template());
        $this->assertSame('Resource not found', WebError::NOT_FOUND->title());
    }

    public function testRegisterRejectsForeignAreaAndDuplicates(): void {
        $cat = new ErrorCodeCatalog();
        $this->assertThrows(ModuleException::class, fn() => $cat->register(RedisFixtureError::class, ['KAFKA']), 'area not owned');
        $cat->register(RedisFixtureError::class, ['REDIS']);
        $this->assertThrows(ModuleException::class, fn() => $cat->register(DuplicateFixtureError::class, ['WEB']), 'duplicate');
        $this->assertThrows(ModuleException::class, fn() => $cat->register(\stdClass::class, ['WEB']), 'not an enum');
        try {
            $cat->register(DuplicateFixtureError::class, ['WEB']);
        } catch (ModuleException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'WINTER-WEB-0001'), $e->getMessage());
            $this->assertTrue(str_contains($e->getMessage(), DuplicateFixtureError::class), $e->getMessage());
            $this->assertSame('WINTER-CORE-0002', ErrorCodes::codeOf($e));
        }
    }

    public function testRegisterRejectsAppCodeWithWinterPrefix(): void {
        $this->assertThrows(ModuleException::class, fn() => (new ErrorCodeCatalog())
            ->register(WinterPrefixFixtureError::class, ErrorCatalogBootstrap::areasOf(WinterPrefixFixtureError::class)));
        $this->assertFalse(ErrorCodes::isAppCode('WINTER-SHOP-0001'));
        $this->assertFalse(ErrorCodes::isAppCode('WB-001'));
        $this->assertTrue(ErrorCodes::isAppCode('SHOP-ORDER-0001'));
    }

    public function testFrozenCatalogRejectsRegister(): void {
        $cat = new ErrorCodeCatalog();
        $cat->freeze();
        $this->assertThrows(WinterLogicException::class, fn() => $cat->register(ShopError::class, ['SHOP']));
        $this->assertFalse($cat->has('SHOP-ORDER-0001'));
    }
}
