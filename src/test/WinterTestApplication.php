<?php
declare(strict_types=1);

namespace dev\winterframework\test;

use dev\winterframework\core\context\WinterServer;
use dev\winterframework\exception\code\TestError;
use dev\winterframework\exception\IllegalStateException;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\stereotype\test\TestBean;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * 2.4+: boots an application once per process for tests, without a server,
 * with test doubles allowed (#[TestBean], boot(beans:)). Routes and AOP
 * state are process-wide, so a process holds one test context: a second
 * boot() with the same arguments returns it, other arguments are refused.
 */
final class WinterTestApplication {
    use Wlf4p;

    /** Intentionally static: one test context per process, never used by production code. */
    private static ?WinterTestContext $booted = null;
    private static ?Throwable $bootError = null;
    private static ?string $bootKey = null;
    private static string $bootedApp = '';
    /** @var array<string, object> kept so the object ids in the boot key stay unique */
    private static array $bootBeans = [];

    private function __construct() {
    }

    /**
     * Modules are loaded and begun as in production; only the server is not
     * started. A boot failure is rethrown unchanged, now and on later calls.
     *
     * @param class-string $appClass a #[WinterBootApplication] starter (its configDirectory and profile are used)
     * @param array<string, object> $beans bean overrides by class/interface or bean name, applied before any bean is built
     * @param array<string, mixed> $properties single property overrides (flat keys, used as given)
     */
    public static function boot(string $appClass, array $beans = [], array $properties = []): WinterTestContext {
        // A failed boot is thrown again to every caller, whatever the arguments.
        if (self::$bootError !== null) {
            throw self::$bootError;
        }
        $key = self::key($appClass, $beans, $properties);
        if (self::$bootKey !== null) {
            if (self::$bootKey !== $key) {
                throw new IllegalStateException('WinterTestApplication already booted ' . self::$bootedApp
                    . '; one application context per process (routes and AOP are process-wide). Use one test'
                    . ' starter, ResettableTestBean fakes, or run the suite in separate processes'
                    . ' (phpunit --process-isolation / paratest).')->withWinterErrorCode(TestError::ALREADY_BOOTED);
            }
            return self::$booted;
        }
        if (WinterServer::isStarted()) {
            throw new IllegalStateException('WinterTestApplication cannot boot inside a running server')
                ->withWinterErrorCode(TestError::BOOT_INSIDE_SERVER);
        }
        self::$bootKey = $key;
        self::$bootedApp = $appClass;
        self::$bootBeans = $beans;
        $start = hrtime(true);
        // The runner reads CLI arguments: a test runner's own (PHPUnit filters, -c ...) must not leak in.
        $savedArgv = $_SERVER['argv'] ?? null;
        $savedGlobal = $GLOBALS['argv'] ?? null;
        $_SERVER['argv'] = [$savedArgv[0] ?? 'winter-test'];
        $GLOBALS['argv'] = $_SERVER['argv'];
        try {
            $runner = new WinterTestRunner($beans, $properties);
            $runner->run($appClass);
            $classes = [];
            foreach ($runner->getContextData()->getResources()->getClassesByAttribute(TestBean::class) as $res) {
                /** @var ClassResource $res */
                $classes[] = $res->getClass()->getName();
            }
            self::$booted = new WinterTestContext($runner->getApplicationContext(), $runner->getWebContext(),
                $classes, $beans);
            self::logInfo('Test context booted for ' . $appClass . ' in ' . (int)((hrtime(true) - $start) / 1e6)
                . ' ms (test beans: ' . (count($classes) + count($beans)) . ')');
            return self::$booted;
        } catch (Throwable $e) {
            self::$bootError = $e;
            throw $e;
        } finally {
            if ($savedArgv === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $savedArgv;
            }
            if ($savedGlobal === null) {
                unset($GLOBALS['argv']);
            } else {
                $GLOBALS['argv'] = $savedGlobal;
            }
        }
    }

    /** The context booted earlier in this process. */
    public static function current(): WinterTestContext {
        if (self::$bootError !== null) {
            throw self::$bootError;
        }
        if (self::$booted === null) {
            throw new IllegalStateException('WinterTestApplication has not booted an application')
                ->withWinterErrorCode(TestError::NOT_BOOTED);
        }
        return self::$booted;
    }

    private static function key(string $appClass, array $beans, array $properties): string {
        $ids = [];
        foreach ($beans as $k => $bean) {
            $ids[(string)$k] = spl_object_id($bean);
        }
        return hash('sha256', serialize([$appClass, $ids, $properties]));
    }
}
