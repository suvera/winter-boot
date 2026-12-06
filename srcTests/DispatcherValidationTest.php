<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\core\web\HandlerInterceptor;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\util\log\LoggerManager;
use dev\winterframework\validation\ConstraintViolationException;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Throwable;
use winterBootTests\Fixtures\Validation\VGuardedController;
use winterBootTests\Fixtures\Validation\VPathController;
use winterBootTests\Fixtures\Validation\VSpyAspect;
use winterBootTests\Fixtures\Validation\VSpyStereo;
use winterBootTests\Fixtures\Validation\VUserController;
use winterBootTests\Fixtures\Validation\VUsernameAvailable;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

final class ValSpyInterceptor implements HandlerInterceptor {
    public array $log = [];

    public function preHandle(HttpRequest $request, ResponseEntity $response): bool {
        $this->log[] = 'preHandle';
        return true;
    }

    public function postHandle(HttpRequest $request, ResponseEntity $response): void {
        $this->log[] = 'postHandle';
    }

    public function afterCompletion(HttpRequest $request, ResponseEntity $response, ?Throwable $ex = null): void {
        $this->log[] = 'afterCompletion:' . ($ex === null ? '-' : $ex::class);
    }
}

final class ValSpyErrorController implements ErrorController {
    public array $seen = [];

    public function __construct(private DefaultResponseRenderer $renderer) {
    }

    public function handleError(HttpRequest $request, ResponseEntity $response, HttpStatus $status, ?Throwable $t = null): void {
        $this->seen[] = [$status->getValue(), $t];
        $response->withStatus($t instanceof \dev\winterframework\exception\HttpRestException ? $t->getStatus() : $status);
        $response->setBody(['custom' => true]);
        $this->renderer->renderAndExit($response, $request);
    }
}

/**
 * Request validation through the real dispatcher (2.4+): Phase A (built-in
 * constraints) before controller interceptors and AOP, Phase B (custom
 * constraints) after AOP begin, the 400 body, and the trace-status fix.
 */
final class DispatcherValidationTest extends TestCase {

    private ValSpyInterceptor $interceptor;
    private ?ValSpyErrorController $customError = null;
    private ?DispatcherHarness $harness = null;

    private const CONTROLLERS = [VUserController::class, VPathController::class, VGuardedController::class];

    /**
     * @param array<string, mixed> $props
     * @param array<string, list<object>> $aop "Class::method" => AOP attributes to register
     */
    private function dispatcher(array $props = [], array $aop = [], bool $customErrorController = false): DispatcherHarness {
        HttpStatus::init();
        $this->interceptor = new ValSpyInterceptor();
        $this->customError = $customErrorController ? new ValSpyErrorController(new DefaultResponseRenderer()) : null;
        return $this->harness = new DispatcherHarness(self::CONTROLLERS, $props, $aop, $this->customError, $this->interceptor);
    }

    private function call(DispatcherHarness $d, string $method, string $uri, array $query = [], ?array $json = null, array $headers = []): array {
        return $d->call($method, $uri, $query, $json, $headers);
    }

    /** @return array{0: mixed, 1: array} result, log records */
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

    private static function badBody(): array {
        return [
            'username' => 'A',
            'email' => 'nope',
            'addresses' => [['street' => 'Main 1', 'zip' => '1234x']],
        ];
    }

    private function reset(): void {
        VUserController::$calls = [];
        VSpyAspect::$log = [];
        VUsernameAvailable::$calls = [];
        VGuardedController::$allow = true;
        VGuardedController::$log = [];
    }

    // ------------------------------------------------------------ Phase A

    public function testInvalidBodyAnswers400WithErrorsList(): void {
        $this->reset();
        [$status, $body] = $this->call($this->dispatcher(), 'POST', '/v/users', [], self::badBody());
        $this->assertSame(400, $status);
        $this->assertSame('Bad Request', $body['message']);
        $this->assertSame('Validation failed', $body['error']);
        $this->assertSame([
            ['field' => 'username', 'in' => 'body', 'code' => 'Length', 'message' => 'length must be between 3 and 32'],
            ['field' => 'username', 'in' => 'body', 'code' => 'Pattern', 'message' => 'has an invalid format'],
            ['field' => 'email', 'in' => 'body', 'code' => 'Email', 'message' => 'must be a well-formed email address'],
            ['field' => 'addresses[0].zip', 'in' => 'body', 'code' => 'Pattern', 'message' => 'must be 5 digits'],
        ], $body['errors']);
        $this->assertFalse(array_key_exists('truncated', $body));
        $this->assertSame([], VUserController::$calls);
    }

    public function testInvalidQueryParamAndPathVariableReported(): void {
        $this->reset();
        $d = $this->dispatcher();
        [$status, $body] = $this->call($d, 'GET', '/v/users', ['limit' => '500', 'sort' => 'DROP TABLE']);
        $this->assertSame(400, $status);
        $this->assertSame([
            ['field' => 'limit', 'in' => 'query', 'code' => 'Range', 'message' => 'must be between 1 and 100'],
            ['field' => 'sort', 'in' => 'query', 'code' => 'Pattern', 'message' => 'has an invalid format'],
        ], $body['errors']);

        [$status, $body] = $this->call($d, 'GET', '/v/users/0');
        $this->assertSame(400, $status);
        $this->assertSame([['field' => 'id', 'in' => 'path', 'code' => 'Range', 'message' => 'must be greater than or equal to 1']], $body['errors']);

        [$status, $body] = $this->call($d, 'GET', '/v/users');
        $this->assertSame(200, $status, 'defaults are valid');
        $this->assertSame(['limit' => 20, 'sort' => 'id'], $body);
    }

    public function testBindingErrorStillWinsOverValidation(): void {
        $this->reset();
        [$status, $body] = $this->call($this->dispatcher(), 'POST', '/v/users', [], ['email' => 'x']);
        $this->assertSame(400, $status);
        $this->assertTrue(str_contains((string)$body['error'], 'Wrong JSON data passed'), (string)$body['error']);
        $this->assertFalse(array_key_exists('errors', $body));
    }

    public function testValidRequestReachesController(): void {
        $this->reset();
        [$status, $body] = $this->call($this->dispatcher(), 'POST', '/v/users', [], [
            'username' => 'bob_1', 'email' => 'bob@example.com', 'age' => 30,
            'addresses' => [['street' => 'Main 1', 'zip' => '12345']],
        ]);
        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true], $body);
        $this->assertSame('create', VUserController::$calls[0]['method']);
    }

    public function testNoConstraintsResponseUnchanged(): void {
        $this->reset();
        $d = $this->dispatcher();
        $this->assertSame([], $this->routeMapping('/v/plain/{n}')->getBuiltinConstraints());
        $this->assertSame([], $this->routeMapping('/v/plain/{n}')->getCustomConstraints());
        [$status, , , $raw] = $this->call($d, 'GET', '/v/plain/007');
        $this->assertSame(200, $status);
        $this->assertSame('{"n":7}', $raw);
    }

    public function testValidationRunsBeforeTransactionalAspect(): void {
        $this->reset();
        $d = $this->dispatcher([], [VUserController::class . '::create' => [new VSpyStereo(new VSpyAspect('tx'))]]);
        [$status] = $this->call($d, 'POST', '/v/users', [], self::badBody());
        $this->assertSame(400, $status);
        $this->assertSame([], VSpyAspect::$log, 'no aspect began for a malformed request');
    }

    public function testRejectedValueNotInBodyOrLogs(): void {
        $this->reset();
        $sentinel = 'SENTINEL_77ab';
        $d = $this->dispatcher(['winter.web.request.enableTrace' => true]);
        [[$status, , , $raw], $records] = $this->captureLogs(fn() => $this->call($d, 'POST', '/v/users', [], [
            'username' => $sentinel, 'email' => $sentinel . '@', 'addresses' => [['street' => 'x', 'zip' => $sentinel]],
        ]));
        $this->assertSame(400, $status);
        $this->assertFalse(str_contains($raw, $sentinel), $raw);
        $sawSummary = false;
        foreach ($records as $r) {
            $this->assertFalse(str_contains($r['message'], $sentinel), $r['message']);
            if (str_contains($r['message'], 'Validation failed: ')) {
                $sawSummary = true;
                $this->assertSame('DEBUG', $r['level_name']);
                $this->assertTrue(str_contains($r['message'], 'username:Pattern'), $r['message']);
            }
        }
        $this->assertTrue($sawSummary, 'one DEBUG summary line');
    }

    public function testValidationDisabledByProperty(): void {
        $this->reset();
        [$status] = $this->call($this->dispatcher(['winter.web.validation.enabled' => false]), 'POST', '/v/users', [], self::badBody());
        $this->assertSame(200, $status);
        $this->assertSame('create', VUserController::$calls[0]['method']);
    }

    public function testPhaseARunsBeforeControllerInterceptor(): void {
        $this->reset();
        [$status] = $this->call($this->dispatcher(), 'POST', '/g/signup', ['n' => '0'], ['username' => 'ok']);
        $this->assertSame(400, $status);
        $this->assertSame([], VGuardedController::$log, 'controller preHandle not reached');
    }

    public function testCustomConstraintNotRunWhenControllerInterceptorVetoes(): void {
        $this->reset();
        VGuardedController::$allow = false;
        [$status] = $this->call($this->dispatcher(), 'POST', '/g/signup', [], ['username' => 'taken']);
        $this->assertSame(403, $status);
        $this->assertSame([], VUsernameAvailable::$calls);
        $this->assertSame(['preHandle'], VGuardedController::$log);
    }

    public function testCustomConstraintNotRunWhenAopAspectStopsExecution(): void {
        $this->reset();
        $d = $this->dispatcher([], [VUserController::class . '::signup' => [new VSpyStereo(new VSpyAspect('guard', true))]]);
        [$status, $body] = $this->call($d, 'POST', '/v/signup', [], ['username' => 'taken']);
        $this->assertSame(403, $status);
        $this->assertSame(['denied' => true], $body);
        $this->assertSame([], VUsernameAvailable::$calls, 'custom constraint never ran');
    }

    public function testCustomConstraintViolationRollsBackViaAspectFailed(): void {
        $this->reset();
        $d = $this->dispatcher([], [VUserController::class . '::signup' => [new VSpyStereo(new VSpyAspect('tx'))]]);
        [$status, $body] = $this->call($d, 'POST', '/v/signup', [], ['username' => 'taken']);
        $this->assertSame(400, $status);
        $this->assertSame([['field' => 'username', 'in' => 'body', 'code' => 'UsernameAvailable', 'message' => 'is already taken']], $body['errors']);
        $this->assertSame(['tx:begin', 'tx:failed:' . ConstraintViolationException::class], VSpyAspect::$log);
        $this->assertSame([], VUserController::$calls);
        $this->assertSame(['username'], VUsernameAvailable::$calls);

        $this->reset();
        [$status] = $this->call($d, 'POST', '/v/signup', [], ['username' => 'free']);
        $this->assertSame(200, $status);
        $this->assertSame(['tx:begin', 'tx:commit'], VSpyAspect::$log);
    }

    public function testPhaseANotRunPhaseBWhenFormatInvalid(): void {
        $this->reset();
        [$status, $body] = $this->call($this->dispatcher(), 'POST', '/v/signup', [], ['username' => ' ']);
        $this->assertSame(400, $status);
        $this->assertSame('NotBlank', $body['errors'][0]['code']);
        $this->assertSame(1, count($body['errors']));
        $this->assertSame([], VUsernameAvailable::$calls);
    }

    public function testPhaseA400CarriesCorsAndRunsAfterCompletion(): void {
        $this->reset();
        $d = $this->dispatcher(['winter.web.cors.allowedOrigins' => ['https://a.io']]);
        [$status, , $res] = $this->call($d, 'POST', '/v/users', [], self::badBody(), ['Origin' => 'https://a.io']);
        $this->assertSame(400, $status);
        $this->assertSame('https://a.io', $res->getHeaders()->getFirst('Access-Control-Allow-Origin'));
        $this->assertSame(['preHandle', 'afterCompletion:' . ConstraintViolationException::class], $this->interceptor->log);
    }

    public function testThrown4xxTraceLogsRealStatus(): void {
        $this->reset();
        $d = $this->dispatcher(['winter.web.request.enableTrace' => true]);
        [[$status], $records] = $this->captureLogs(fn() => $this->call($d, 'GET', '/v/boom'));
        $this->assertSame(409, $status);
        $finish = array_values(array_filter($records, fn($r) => str_contains($r['message'], 'TRACE FINISH')));
        $this->assertSame(1, count($finish));
        $this->assertTrue(str_contains($finish[0]['message'], '-> 409'), $finish[0]['message']);
    }

    public function testErrorControllerStatusArgumentUnchanged(): void {
        $this->reset();
        $d = $this->dispatcher([], [], true);
        [$status, $body] = $this->call($d, 'GET', '/v/boom');
        $this->assertSame(409, $status);
        $this->assertSame(['custom' => true], $body);
        $this->assertSame(500, $this->customError->seen[0][0], 'thrown failures still pass INTERNAL_SERVER_ERROR');
    }

    public function testCustomErrorControllerReceivesViolationException(): void {
        $this->reset();
        $d = $this->dispatcher([], [], true);
        [$status, $body] = $this->call($d, 'POST', '/v/users', [], self::badBody());
        $this->assertSame(400, $status);
        $this->assertSame(['custom' => true], $body);
        [$passed, $t] = $this->customError->seen[0];
        $this->assertSame(400, $passed);
        $this->assertTrue($t instanceof ConstraintViolationException);
        $this->assertSame(4, count($t->getViolations()));
    }

    public function testTruncatedFlagInBody(): void {
        $this->reset();
        [$status, $body] = $this->call($this->dispatcher(['winter.web.validation.maxErrors' => 2]), 'POST', '/v/users', [], self::badBody());
        $this->assertSame(400, $status);
        $this->assertSame(2, count($body['errors']));
        $this->assertTrue($body['truncated']);
    }

    public function testMultiPathRouteDoesNotDuplicateMetadata(): void {
        $m = $this->routeMapping('/p/a/{id}');
        $this->assertSame(2, count($m->getUriPaths()));
        $this->assertSame(2, count($m->getBuiltinConstraints()), 'one entry per parameter, not per path');
        $d = $this->dispatcher();
        [$status, $body] = $this->call($d, 'GET', '/p/b/0', ['q' => '']);
        $this->assertSame(400, $status);
        $this->assertSame(['id:Range', 'q:NotBlank'], array_map(fn($e) => $e['field'] . ':' . $e['code'], $body['errors']));
    }

    public function testCollectsViaStaticHelperWithoutServer(): void {
        $m = $this->routeMapping('/v/users/{id}');
        $run = (new \dev\winterframework\validation\DefaultValidator())->validateParameters(
            $m->getBuiltinConstraints(), ['id' => 0], [], \dev\winterframework\validation\DefaultValidator::PHASE_BUILTIN
        );
        $this->assertSame('id', $run->getViolations()[0]->field);
    }

    private function routeMapping(string $path, string $method = 'GET'): RequestMapping {
        foreach (self::CONTROLLERS as $cls) {
            foreach (DispatcherHarness::resource($cls)->getMethods() as $m) {
                foreach ($m->getAttributes() as $attr) {
                    if ($attr instanceof RequestMapping && in_array($method, $attr->method, true)) {
                        foreach ($attr->getUriPaths() as $p => $u) {
                            if ('/' . trim((string)$p, '/') === $path) {
                                return $attr;
                            }
                        }
                    }
                }
            }
        }
        throw new \RuntimeException('no route ' . $path);
    }

    public function testNestedDtoConstraintErrorFailsBoot(): void {
        try {
            \dev\winterframework\reflection\ClassResourceScanner::getDefaultScanner()
                ->scanDefaultClass(\winterBootTests\Fixtures\Validation\VBadNestedController::class);
            $this->assertTrue(false, 'boot must fail');
        } catch (\Throwable $e) {
            $chain = '';
            for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                $chain .= $x->getMessage() . ' | ';
            }
            $this->assertTrue(str_contains($chain, 'VBadInner::$x'), $chain);
            $this->assertTrue(str_contains($chain, 'does not compile'), $chain);
        }
    }

    public function testCycleNeverHidesCustomConstraint(): void {
        foreach ([['VCycA', 'VCycB'], ['VCycB', 'VCycA']] as [$first, $second]) {
            \dev\winterframework\validation\meta\ConstraintMetadataRegistry::clear();
            $ns = 'winterBootTests\\Fixtures\\Validation\\';
            $this->assertTrue(\dev\winterframework\validation\meta\ConstraintMetadataRegistry::mayReachCustom($ns . $first), $first);
            $this->assertTrue(\dev\winterframework\validation\meta\ConstraintMetadataRegistry::mayReachCustom($ns . $second), $second);
        }
        $this->assertFalse(\dev\winterframework\validation\meta\ConstraintMetadataRegistry::mayReachCustom(
            \winterBootTests\Fixtures\Validation\VClosedRoot::class
        ), 'closed tree of built-ins only');
    }

    public function testValidationGroupsOnRequestBody(): void {
        $h = new DispatcherHarness([\winterBootTests\Fixtures\Validation\VExtraController::class]);
        [$status, $body] = $h->call('POST', '/x/group', [], ['always' => '']);
        $this->assertSame(400, $status);
        $this->assertSame(['onCreate:NotBlank'], array_map(fn($e) => $e['field'] . ':' . $e['code'], $body['errors']),
            'only the selected group runs');
        [$status] = $h->call('POST', '/x/group', [], ['onCreate' => 'x']);
        $this->assertSame(200, $status);
    }

    public function testRawStringBodyConstraint(): void {
        $h = new DispatcherHarness([\winterBootTests\Fixtures\Validation\VExtraController::class]);
        [$status, $body] = $h->call('POST', '/x/raw', [], ['k' => 'long value']);
        $this->assertSame(400, $status);
        $this->assertSame([['field' => 'raw', 'in' => 'body', 'code' => 'Length', 'message' => 'length must be at most 5']], $body['errors']);
        [$status, $body] = $h->call('POST', '/x/raw', [], []);
        $this->assertSame(200, $status);
        $this->assertSame(['len' => 2], $body);
    }

    public function testValidationFailuresCounted(): void {
        $h = new DispatcherHarness(self::CONTROLLERS, [], [], null, null, [], \Prometheus\Storage\InMemory::class);
        [$status] = $h->call('POST', '/v/users', [], self::badBody());
        $this->assertSame(400, $status);
        /** @var \dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry $m */
        $m = $h->appCtx->byClass[\dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry::class];
        $text = $m->getFormatted();
        $this->assertTrue(str_contains($text,
            'http_validation_failures{path="/v/users",method="POST",phase="builtin",code="Pattern"} 2'), $text);
        $this->assertTrue(str_contains($text,
            'http_validation_failures{path="/v/users",method="POST",phase="builtin",code="Email"} 1'), $text);
        $this->assertFalse(str_contains($text, 'nope'), 'never values');
    }
}
