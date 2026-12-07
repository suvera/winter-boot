<?php

declare(strict_types=1);

namespace winterBootTests\fixtures;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\test\WinterTestApplication;
use Throwable;
use winterBootTests\fixtures\testbeanapp\CheckoutService;
use winterBootTests\fixtures\testbeanapp\FakePaymentGateway;
use winterBootTests\fixtures\testbeanapp\FakeQuoteClient;
use winterBootTests\fixtures\testbeanapp\Greeter;
use winterBootTests\fixtures\testbeanapp\PaymentGateway;
use winterBootTests\fixtures\testbeanapp\PaymentGatewayImpl;
use winterBootTests\fixtures\testbeanapp\ReadyProbe;
use winterBootTests\fixtures\testbeanapp\RecordingModule;
use winterBootTests\fixtures\testbeanapp\TestBeanApp;

/** WinterTestApplication scenarios run by test-boot.php, one per process. */
final class TestBootScenarios {
    private static function fail(Throwable $e): array {
        return ['class' => $e::class, 'code' => method_exists($e, 'getWinterErrorCode') ? $e->getWinterErrorCode()->value : '',
            'message' => $e->getMessage()];
    }

    private static function fakeGreeter(): Greeter {
        return new class extends Greeter {
            public function greet(): string {
                return 'fake';
            }
        };
    }

    public static function replace(): array {
        $argv = $_SERVER['argv'];
        $greeter = self::fakeGreeter();
        $props = ['custom.flag' => 'on'];
        $mailer = new \stdClass();
        $t = WinterTestApplication::boot(TestBeanApp::class, [Greeter::class => $greeter, 'mailer' => $mailer], $props);
        $ctx = $t->getApplicationContext();
        $checkout = $ctx->beanByClass(CheckoutService::class);
        $gateway = $ctx->beanByClass(PaymentGateway::class);
        $charge = $checkout->gateway->charge(5);
        $before = count($gateway->charges);
        $t->resetTestBeans();
        $again = WinterTestApplication::boot(TestBeanApp::class, [Greeter::class => $greeter, 'mailer' => $mailer], $props) === $t;
        try {
            WinterTestApplication::boot(TestBeanApp::class, [], $props);
            $other = null;
        } catch (Throwable $e) {
            $other = self::fail($e);
        }
        return [
            'checkoutBuiltEagerly' => CheckoutService::$built,
            'gatewayIsFake' => $checkout->gateway instanceof FakePaymentGateway && $checkout->gateway === $gateway,
            'charge' => $charge,
            'chargesBeforeReset' => $before,
            'chargesAfterReset' => count($gateway->charges),
            'clientByType' => $checkout->quotes instanceof FakeQuoteClient ? $checkout->quotes->price() : null,
            'clientByName' => $ctx->beanByName('quoteClient') === $checkout->quotes,
            'greeterByType' => $checkout->greeter === $greeter && $ctx->beanByClass(Greeter::class) === $greeter,
            'greeterByName' => $ctx->beanByName('greeter') === $greeter,
            'mailerByName' => $ctx->beanByName('mailer') === $mailer,
            'testBeanName' => $ctx->beanByName('quotes') === $checkout->quotes,
            'realGatewayBuilt' => PaymentGatewayImpl::$built,
            'fakeAutowired' => $gateway->greeter === $greeter,
            'moduleBegun' => RecordingModule::$begun,
            'readyRan' => ReadyProbe::$ran,
            'property' => $ctx->getProperty('custom.flag'),
            'sameContext' => $again,
            'otherArgs' => $other,
            'current' => WinterTestApplication::current() === $t,
            'argvRestored' => $_SERVER['argv'] === $argv,
            'appContext' => $ctx instanceof ApplicationContext,
        ];
    }

    public static function failureRemembered(): array {
        $beans = [Greeter::class => new \stdClass()];
        $first = $second = null;
        try {
            WinterTestApplication::boot(TestBeanApp::class, $beans);
        } catch (Throwable $e) {
            $first = $e;
        }
        try {
            WinterTestApplication::boot(TestBeanApp::class, $beans);
        } catch (Throwable $e) {
            $second = $e;
        }
        $other = $current = null;
        try {
            WinterTestApplication::boot(TestBeanApp::class);
        } catch (Throwable $e) {
            $other = $e;
        }
        try {
            WinterTestApplication::current();
        } catch (Throwable $e) {
            $current = $e;
        }
        return ['first' => $first ? self::fail($first) : null, 'same' => $first !== null && $first === $second,
            'otherArgsSame' => $other === $first, 'currentSame' => $current === $first];
    }

    public static function coreBean(): array {
        try {
            WinterTestApplication::boot(TestBeanApp::class, [ApplicationContext::class => new \stdClass()]);
            return [];
        } catch (Throwable $e) {
            return self::fail($e);
        }
    }

    public static function twoDoubles(): array {
        try {
            WinterTestApplication::boot(TestBeanApp::class, [PaymentGateway::class => new FakePaymentGateway()]);
            return [];
        } catch (Throwable $e) {
            return self::fail($e);
        }
    }

    public static function moduleHoldsReplaced(): array {
        $modules = [['module' => 'winterBootTests\\fixtures\\testbeanapp\\GreeterModule', 'enabled' => true]];
        try {
            WinterTestApplication::boot(TestBeanApp::class, [Greeter::class => self::fakeGreeter()], ['modules' => $modules]);
            return [];
        } catch (Throwable $e) {
            return self::fail($e);
        }
    }

    public static function notBooted(): array {
        try {
            WinterTestApplication::current();
            return [];
        } catch (Throwable $e) {
            return self::fail($e);
        }
    }

}
