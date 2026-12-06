<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\WinterAopInterceptor;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\stereotype\validation\Validated;
use dev\winterframework\type\AttributeList;
use dev\winterframework\util\log\LoggerManager;
use dev\winterframework\validation\ConstraintViolationException;
use dev\winterframework\validation\MethodConstraintViolationException;
use dev\winterframework\validation\ValidatedAspect;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use ReflectionMethod;
use winterBootTests\Fixtures\Validation\VGroupDto;
use winterBootTests\Fixtures\Validation\VOrderedSpyStereo;
use winterBootTests\Fixtures\Validation\VServiceController;
use winterBootTests\Fixtures\Validation\VSignup;
use winterBootTests\Fixtures\Validation\VSpyAspect;
use winterBootTests\Fixtures\Validation\VSpyStereo;
use winterBootTests\Fixtures\Validation\VTransferService;
use winterBootTests\Fixtures\Validation\VUsernameAvailable;
use winterBootTests\Fixtures\Validation\VValidatedController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\NativeAdvice;
use winterBootTests\Support\TestCase;

/**
 * #[Validated] on service methods (2.4+): arguments checked in the aspect's
 * begin(), after authorization aspects and before resource aspects.
 */
final class ValidatedAspectTest extends TestCase {

    private function validated(string $method, array $args = []): Validated {
        $v = new Validated(...$args);
        $v->init(RefMethod::getInstance(new ReflectionMethod(VTransferService::class, $method)));
        return $v;
    }

    /** @return array{0: mixed, 1: array} */
    private function captureLogs(callable $fn): array {
        $handler = new TestHandler(Level::Debug);
        $logger = LoggerManager::getLogger();
        $logger->pushHandler($handler);
        try {
            $out = $fn();
        } finally {
            $logger->popHandler();
        }
        return [$out, $handler->getRecords()];
    }

    /** A real interceptor over the given attributes of a VTransferService method. */
    private function interceptor(string $method, array $attributes): WinterAopInterceptor {
        $methRes = new MethodResource();
        $methRes->setMethod(RefMethod::getInstance(new ReflectionMethod(VTransferService::class, $method)));
        $methRes->setAttributes(AttributeList::ofArray($attributes));
        return new WinterAopInterceptor(new ClassResource(), $methRes, new ApplicationContextData(), new McpTestCtx());
    }

    private function begin(WinterAopInterceptor $i, array $args): ?\Throwable {
        try {
            $i->aspectBegin(new AopExecutionContext(new VTransferService(), $args));
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    public function testServiceMethodParamsValidated(): void {
        $appCtx = new McpTestCtx();
        NativeAdvice::activate([VTransferService::class], $appCtx);
        try {
            $svc = new VTransferService();
            try {
                $svc->transfer('bad', 0.0);
                $this->assertTrue(false, 'expected a violation');
            } catch (MethodConstraintViolationException $e) {
                $this->assertSame(['iban:Pattern', 'amount:Range'],
                    array_map(fn($v) => $v->field . ':' . $v->code, $e->getViolations()));
                $this->assertSame('param', $e->getViolations()[0]->in);
                $this->assertSame(VTransferService::class . '::transfer', $e->getMethod());
                $this->assertFalse($e instanceof \dev\winterframework\exception\HttpRestException);
            }
            $this->assertSame([], $svc->calls, 'body never ran');
            $this->assertSame('done', $svc->transfer('DE12345678901234567890', 5.0));
        } finally {
            NativeAdvice::deactivate();
        }
    }

    public function testValidatedOnControllerWarnsAndNoops(): void {
        [, $records] = $this->captureLogs(function () use (&$v) {
            $v = new Validated();
            $v->init(RefMethod::getInstance(new ReflectionMethod(VValidatedController::class, 'get')));
        });
        $this->assertTrue($v->isNoop());
        $warn = array_filter($records, fn($r) => $r['level_name'] === 'WARNING' && str_contains($r['message'], 'redundant'));
        $this->assertSame(1, count($warn));
    }

    public function testNoConstrainedParameterWarnsAndNoops(): void {
        [, $records] = $this->captureLogs(fn() => $this->validated('nothing'));
        $warn = array_filter($records, fn($r) => $r['level_name'] === 'WARNING' && str_contains($r['message'], 'no constrained parameter'));
        $this->assertSame(1, count($warn));
        $this->assertTrue($this->validated('nothing')->isNoop());
    }

    public function testGroupsOnValidated(): void {
        $i = $this->interceptor('grouped', [$this->validated('grouped', [['create']])]);
        $e = $this->begin($i, [new VGroupDto()]);
        $this->assertTrue($e instanceof MethodConstraintViolationException);
        $this->assertSame(['dto.onCreate:NotBlank'], array_map(fn($v) => $v->field . ':' . $v->code, $e->getViolations()));
    }

    public function testOmittedArgumentsTakeDeclaredDefaults(): void {
        $v = $this->validated('boundary', [[], true]);
        $this->assertSame(['name' => 'x', 'signup' => null], ValidatedAspect::argumentsByName($v, ['x']));
        $e = $this->begin($this->interceptor('boundary', [$v]), []);
        $this->assertTrue($e instanceof ConstraintViolationException, 'default null fails NotBlank');
        $s = new VSignup();
        $s->username = '';
        $e = $this->begin($this->interceptor('boundary', [$v]), ['ok', $s]);
        $this->assertSame(['signup.username:NotBlank'], array_map(fn($x) => $x->field . ':' . $x->code, $e->getViolations()));
    }

    public function testServiceViolationDefaultsTo500WithoutDetail(): void {
        $h = new DispatcherHarness([VServiceController::class]);
        NativeAdvice::activate([VTransferService::class], $h->appCtx);
        VServiceController::$service = new VTransferService();
        try {
            [[$status, $body, , $raw], $records] = $this->captureLogs(fn() => $h->call('POST', '/s/transfer', ['iban' => 'NOPE']));
        } finally {
            NativeAdvice::deactivate();
        }
        $this->assertSame(500, $status);
        $this->assertNull($body['error']);
        $this->assertFalse(str_contains($raw, 'iban'), $raw);
        $this->assertFalse(array_key_exists('errors', $body));
        $warn = array_values(array_filter($records, fn($r) => $r['level_name'] === 'WARNING' && str_contains($r['message'], 'Invalid arguments')));
        $this->assertSame(1, count($warn));
        $this->assertTrue(str_contains($warn[0]['message'], 'iban:Pattern'), $warn[0]['message']);
        $this->assertFalse(str_contains($warn[0]['message'], 'NOPE'), 'value never logged');
    }

    public function testClientErrorTrueRendersAs400ThroughDispatcher(): void {
        $h = new DispatcherHarness([VServiceController::class]);
        NativeAdvice::activate([VTransferService::class], $h->appCtx);
        VServiceController::$service = new VTransferService();
        try {
            [$status, $body] = $h->call('POST', '/s/boundary', ['name' => ' ']);
            [$okStatus] = $h->call('POST', '/s/boundary', ['name' => 'ann']);
        } finally {
            NativeAdvice::deactivate();
        }
        $this->assertSame(400, $status);
        $this->assertSame([['field' => 'name', 'in' => 'param', 'code' => 'NotBlank', 'message' => 'must not be blank']], $body['errors']);
        $this->assertSame(200, $okStatus);
    }

    public function testValidatedOrderedAfterGuardAndBeforeTransactional(): void {
        // Declared last, begins after the guard (order -1000) and before tx (order 0).
        $attrs = fn(bool $deny) => [
            new VSpyStereo(new VSpyAspect('tx')),
            new VOrderedSpyStereo(new VSpyAspect('guard', $deny), -1000),
            $this->validated('custom', [[], true]),
        ];

        VSpyAspect::$log = [];
        VUsernameAvailable::$calls = [];
        $this->begin($this->interceptor('custom', $attrs(true)), ['taken']);
        $this->assertSame([], VUsernameAvailable::$calls, 'guard denial: custom constraint never called');
        $this->assertSame(['guard:begin', 'guard:beginFailed'], VSpyAspect::$log);

        VSpyAspect::$log = [];
        $e = $this->begin($this->interceptor('custom', $attrs(false)), ['taken']);
        $this->assertTrue($e instanceof ConstraintViolationException);
        $this->assertSame(['username'], VUsernameAvailable::$calls);
        $this->assertSame(['guard:begin', 'guard:beginFailed'], VSpyAspect::$log, 'tx never began');

        VSpyAspect::$log = [];
        $this->assertNull($this->begin($this->interceptor('custom', $attrs(false)), ['free']));
        $this->assertSame(['guard:begin', 'tx:begin'], VSpyAspect::$log);
    }

    public function testNoWarningForGuardBeforeValidated(): void {
        [, $records] = $this->captureLogs(fn() => $this->validated('transfer'));
        $this->assertSame([], array_values(array_filter($records, fn($r) => $r['level_name'] === 'WARNING')));
    }
}
