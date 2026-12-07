<?php

declare(strict_types=1);

namespace dev\winterframework\core\app;

use dev\winterframework\resilience\ratelimit\RateLimiterRegistry;
use dev\winterframework\resilience\shedding\LoadShedder;
use dev\winterframework\resilience\retry\RetryExecutor;
use dev\winterframework\core\context\WinterServer;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\websocket\SwooleWebSocketTransport;
use dev\winterframework\core\web\websocket\WebSocketConfig;
use dev\winterframework\core\web\websocket\WebSocketEndpoint;
use dev\winterframework\core\web\websocket\WebSocketHandlerRegistry;
use dev\winterframework\core\web\websocket\WebSocketSessionRegistry;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\web\websocket\WebSocketSessions;
use dev\winterframework\core\context\WinterWebSwooleContext;
use dev\winterframework\exception\WinterException;
use dev\winterframework\io\kv\KvClient;
use dev\winterframework\io\kv\KvConfig;
use dev\winterframework\io\kv\KvServerProcess;
use dev\winterframework\io\kv\KvTemplate;
use dev\winterframework\io\metrics\prometheus\KvAdapter;
use dev\winterframework\io\process\AsyncWorkerProcess;
use dev\winterframework\io\process\ProcessType;
use dev\winterframework\io\process\ScheduleWorkerProcess;
use dev\winterframework\io\process\OutboxRelayProcess;
use dev\winterframework\pdbc\DataSource;
use dev\winterframework\event\EventListenerRegistry;
use dev\winterframework\event\EventsConfig;
use dev\winterframework\event\outbox\OutboxRelay;
use dev\winterframework\event\outbox\OutboxStore;
use dev\winterframework\io\queue\QueueClient;
use dev\winterframework\io\queue\QueueConfig;
use dev\winterframework\io\queue\QueueServerProcess;
use dev\winterframework\io\queue\QueueSharedTemplate;
use dev\winterframework\io\timer\IdleCheckRegistry;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\stereotype\cli\DaemonThread;
use dev\winterframework\stereotype\OnWorkerStart;
use dev\winterframework\stereotype\OnWorkerStop;
use dev\winterframework\stereotype\task\EnableAsync;
use dev\winterframework\stereotype\task\EnableScheduling;
use dev\winterframework\task\async\AsyncQueueStoreManager;
use dev\winterframework\task\async\AsyncTaskPoolExecutor;
use dev\winterframework\task\scheduling\ScheduledTaskDefinition;
use dev\winterframework\task\scheduling\ScheduledTaskRegistry;
use dev\winterframework\task\scheduling\SchedulingDefaults;
use dev\winterframework\exception\code\CronError;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\task\scheduling\ScheduledTaskPoolExecutor;
use dev\winterframework\task\scheduling\stereotype\Scheduled;
use dev\winterframework\task\TaskPoolExecutor;
use dev\winterframework\web\http\SwooleRequest;
use dev\winterframework\web\http\SwooleResponseEntity;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\HTTP\Server;
use Swoole\Process;
use Throwable;
use function Ramsey\Uuid\v4;
use dev\winterframework\exception\code\ConfigError;
use dev\winterframework\exception\code\WsError;

class WinterWebSwooleApplication extends WinterApplicationRunner implements WinterApplication {

    protected WinterWebSwooleContext $webContext;
    protected ?WinterServer $winterServer = null;
    protected ?WebSocketEndpoint $webSocketEndpoint = null;

    public function __construct() {
        parent::__construct();
    }

    protected function runBootApp(): void {
        $this->webContext = new WinterWebSwooleContext(
            $this->appCtxData,
            $this->applicationContext
        );

        $this->startServer();
    }

    public function serveRequest(Request $request, Response $response): void {
        $wrapperReq = new SwooleRequest($request, $response);
        $server = $this->winterServer?->getServer();
        $fd = $response->fd;
        // Lets a streamed response notice a gone client without writing.
        $wrapperResp = new SwooleResponseEntity(
            $response,
            $server !== null ? static fn(): bool => $server->exist($fd) : null
        );

        $this->webContext->getDispatcher()->dispatch($wrapperReq, $wrapperResp);
    }

    protected function startServer() {
        $wServer = new WinterServer($this->applicationContext, $this->appCtxData);
        $this->winterServer = $wServer;

        $args = $this->getServerArgs();
        if (is_array($args)) {
            $wServer->setServerArgs($args);
        }

        $this->buildSharedServer($wServer);
        if ($this->bootApp->getAttribute(EnableAsync::class) != null) {
            $this->buildAsyncPlatform($wServer);
        }
        if ($this->bootApp->getAttribute(EnableScheduling::class) != null) {
            $this->buildScheduledPlatform($wServer);
        }

        $this->buildOutboxRelay($wServer);

        $wServer->addEventCallback('request', [$this, 'serveRequest']);
        $this->buildWebSocket($wServer);

        $wServer->addEventCallback('start', function (Server $server) use ($wServer) {
            // NOTE: Do NOT call posix_setpgid() here or in the worker/manager
            // callbacks. Every process must stay in the terminal's foreground
            // process group so Ctrl+C (SIGINT) reaches it. In SWOOLE_BASE mode
            // master_pid is a worker's own pid (or 0), so setpgid() would move
            // workers into new groups the terminal never signals; shutdown
            // stops them through the pid table instead.
            $wServer->addPid('master', $server->master_pid, ProcessType::MASTER);
            self::logInfo("Http server started on $server->host:" . $server->port . ', pid:' . getmypid()
                . ', master_pid:' . $server->master_pid);
        });

        $wServer->addEventCallback('workerStart', function (Server $server, int $workerId) use ($wServer) {
            /** @var IdleCheckRegistry $idleCheck */
            $idleCheck = $wServer->getAppCtx()->beanByClass(IdleCheckRegistry::class);
            $idleCheck->initialize();

            if ($workerId < $server->setting['worker_num']) {
                $psType = ProcessType::HTTP_WORKER;
                self::logInfo("Http Worker($workerId) started " . ', pid:' . getmypid()
                    . ', master_pid:' . $server->master_pid);
            } else {
                $psType = ProcessType::TASK_WORKER;
                self::logInfo("Task Worker($workerId) started " . ', pid:' . getmypid()
                    . ', master_pid:' . $server->master_pid);
            }

            $wServer->addPid('worker-' . $workerId, getmypid(), $psType);
            // 2.4+: freezes limiter registration; HTTP worker 0 sweeps the pod's rate-limit table.
            RateLimiterRegistry::of($wServer->getAppCtx())?->startWorker($workerId, (int)$server->setting['worker_num']);
            // 2.4+: load shedding warm-up; HTTP worker 0 samples the pod's CPU.
            if ($workerId < (int)$server->setting['worker_num']) {
                LoadShedder::of($wServer->getAppCtx())?->startWorker($workerId, (int)$server->setting['worker_num']);
            }
        }, true);

        $wServer->addEventCallback('managerStart', function (Server $server) use ($wServer) {
            $wServer->addPid('manager', getmypid(), ProcessType::MANAGER);

            /** @var IdleCheckRegistry $idleCheck */
            $idleCheck = $wServer->getAppCtx()->beanByClass(IdleCheckRegistry::class);
            $idleCheck->initialize();
            self::logInfo("Http Manager started " . ', pid:' . getmypid()
                . ', master_pid:' . $server->master_pid);
        }, true);

        $wServer->addEventCallback('pipeMessage', function (Server $server, $srcWorkerId, $data) {
            if (str_starts_with($data, 'json:')) {
                $json = json_decode(substr($data, 5), true);
                switch ($json['cmd']) {
                    case 'shutdown':
                        echo $json['message'] . "\n";
                        Process::kill($server->master_pid, SIGKILL);
                        break;

                    default:
                        self::logWarning("Worker '$srcWorkerId' sent a message to server: $data");
                        break;
                }
            } else {
                self::logWarning("Worker '$srcWorkerId' sent a message to server: $data");
            }
        });

        $this->registerWorkerLifecycle($wServer);

        $this->buildKvStore($wServer);
        $this->buildQueueStore($wServer);
        $this->beginModules();
        $this->beginDaemonThreads($wServer);
        $this->onApplicationReady();
        // 2.4+: built once in the master; workers inherit the strings.
        $this->webContext->buildOpenApiDocuments();

        $wServer->start();
    }

    /**
     * No timer in the master: a Swoole timer creates the event loop, and
     * Swoole >= 6.2 then refuses to start the server. Workers and the
     * manager start their own timers (see the workerStart/managerStart
     * callbacks).
     */
    protected function startIdleCheckTimer(): void {
    }

    /**
     * Runs #[OnWorkerStart] / #[OnWorkerStop] beans inside each HTTP and
     * task worker, after the framework's own worker setup. A failing start
     * hook fails the worker (Swoole restarts it); a failing stop hook is
     * logged so the remaining hooks still run.
     */
    protected function registerWorkerLifecycle(WinterServer $wServer): void {
        $startClasses = $this->classesByAttribute(OnWorkerStart::class);
        $stopClasses = $this->classesByAttribute(OnWorkerStop::class);

        $beanOf = fn(string $cls): object => $this->applicationContext->beanByClass($cls);

        // 2.4+: an exiting worker stops retrying before the next backoff sleep
        // (a sleeping coroutine is destroyed, not resumed, when it exits).
        $wServer->addEventCallback('workerExit', static function (): void {
            RetryExecutor::markStopping();
        });

        if ($startClasses) {
            $wServer->addEventCallback('workerStart', function (Server $server, int $workerId) use ($startClasses, $beanOf) {
                self::runWorkerHooks($startClasses, $beanOf, $workerId, false);
            });
        }
        if ($stopClasses) {
            $wServer->addEventCallback('workerStop', function (Server $server, int $workerId) use ($stopClasses, $beanOf) {
                self::runWorkerHooks($stopClasses, $beanOf, $workerId, true);
            });
        }
    }

    /**
     * @param string[] $classes #[OnWorkerStart] or #[OnWorkerStop] bean classes, in order
     * @param callable(string): object $beanOf bean lookup
     */
    public static function runWorkerHooks(array $classes, callable $beanOf, int $workerId, bool $stop): void {
        foreach ($classes as $cls) {
            if (!$stop) {
                /** @var WorkerStartEvent $bean */
                $bean = $beanOf($cls);
                $bean->onWorkerStart($workerId);
                continue;
            }
            try {
                /** @var WorkerStopEvent $bean */
                $bean = $beanOf($cls);
                $bean->onWorkerStop($workerId);
            } catch (Throwable $e) {
                self::logException($e);
            }
        }
    }

    /** @return string[] unique class names carrying $attribute */
    private function classesByAttribute(string $attribute): array {
        $classes = [];
        foreach ($this->resources->getClassesByAttribute($attribute) as $clsRes) {
            /** @var ClassResource $clsRes */
            $classes[$clsRes->getClass()->getName()] = true;
        }
        return array_keys($classes);
    }

    protected function getServerArgs(): array {
        $args = [];
        $prop = $this->appCtxData->getPropertyContext();

        $pf = 'server.swoole.';
        $pfLen = strlen($pf);

        foreach ($prop->getAll() as $key => $value) {
            if (str_starts_with($key, $pf)) {
                $args[substr($key, $pfLen)] = self::coerceServerArg($value);
            }
        }

        // Absent means Swoole's default (0: no runtime hooks).
        if (array_key_exists('hook_flags', $args)) {
            $args['hook_flags'] = self::resolveHookFlags($args['hook_flags']);
        }

        return $args;
    }

    /**
     * "$env.X" references always resolve to strings; Swoole reads 'false'
     * as truthy, so integer and boolean strings get their native type.
     */
    public static function coerceServerArg(mixed $value): mixed {
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match('/^-?[0-9]+$/', $value)) {
            return (int)$value;
        }
        return match (strtolower($value)) {
            'true' => true,
            'false' => false,
            default => $value,
        };
    }

    /**
     * server.swoole.hook_flags accepts a number, a SWOOLE_HOOK_* constant
     * name, or a list of names OR'ed together; a "-NAME" entry removes that
     * flag (e.g. [SWOOLE_HOOK_ALL, -SWOOLE_HOOK_CURL]). Unknown names fail
     * startup instead of silently running without the intended hooks.
     */
    public static function resolveHookFlags(mixed $value): int {
        if (is_int($value)) {
            return $value;
        }
        $flags = 0;
        foreach (is_array($value) ? $value : [$value] as $entry) {
            if (is_int($entry) || (is_string($entry) && ctype_digit($entry))) {
                $flags |= (int)$entry;
                continue;
            }
            $name = is_string($entry) ? trim($entry) : '';
            $remove = str_starts_with($name, '-');
            if ($remove) {
                $name = ltrim(substr($name, 1));
            }
            if (!str_starts_with($name, 'SWOOLE_HOOK_')) {
                $name = 'SWOOLE_HOOK_' . strtoupper($name);
            }
            if (!preg_match('/^SWOOLE_HOOK_[A-Z_]+$/', $name) || !defined($name)) {
                throw new WinterException('Invalid server.swoole.hook_flags entry: '
                    . (is_scalar($entry) ? (string)$entry : get_debug_type($entry)))
                    ->withWinterErrorCode(ConfigError::INVALID_HOOK_FLAG);
            }
            $bit = (int)constant($name);
            $flags = $remove ? ($flags & ~$bit) : ($flags | $bit);
        }
        return $flags;
    }

    /**
     * WebSocket support (#[WebSocketController] or server.websocket.enabled):
     * the handshake, message and close events, and per-worker timers for the
     * idle/heartbeat sweep and 1001 closes when the worker exits (reload or
     * shutdown). The WebSocketSessions bean
     * is registered either way so it can always be autowired.
     */
    protected function buildWebSocket(WinterServer $wServer): void {
        $sessionRegistry = new WebSocketSessionRegistry();
        $this->appCtxData->getBeanProvider()->registerInternalBean(
            new WebSocketSessions($sessionRegistry),
            WebSocketSessions::class,
            false
        );
        if (!$wServer->isWebSocket()) {
            return;
        }
        $dispatcher = $this->webContext->getDispatcher();
        if (!$dispatcher instanceof DispatcherServlet) {
            throw new WinterException('WebSocket support needs the DispatcherServlet')
                ->withWinterErrorCode(WsError::NEEDS_DISPATCHER);
        }
        $config = WebSocketConfig::fromProperties($this->appCtxData->getPropertyContext());
        foreach ($config->swooleSettings($wServer->getServerArgs()) as $name => $value) {
            $wServer->addServerArg($name, $value);
        }
        $registry = WebSocketHandlerRegistry::fromResources($this->resources);
        /** @var \Swoole\WebSocket\Server $server */
        $server = $wServer->getServer();
        $endpoint = new WebSocketEndpoint(
            $this->applicationContext,
            $dispatcher,
            $this->appCtxData->getInterceptorRegistry(),
            $registry,
            $sessionRegistry,
            $config,
            new SwooleWebSocketTransport($server),
            $this->applicationContext->beanByClass(PrometheusMetricRegistry::class)
        );
        $this->webSocketEndpoint = $endpoint;

        $wServer->addEventCallback('handshake', [$endpoint, 'onHandshake']);
        $wServer->addEventCallback('message', [$endpoint, 'onMessage']);
        $wServer->addEventCallback('close', [$endpoint, 'onClose']);
        $wServer->addEventCallback('workerStart', function (Server $server, int $workerId) use ($endpoint) {
            if ($workerId < $server->setting['worker_num']) {
                $endpoint->startTimer(static fn(): bool => $server->getWorkerStatus() === SWOOLE_WORKER_EXIT);
            }
        });
        $wServer->addEventCallback('workerStop', function (Server $server, int $workerId) use ($endpoint) {
            $endpoint->onWorkerStop();
        });

        self::logInfo('WebSocket endpoints: ' . ($registry->isEmpty() ? '(none)' : implode(', ', $registry->getPaths())));
    }

    protected function buildSharedServer(WinterServer $wServer): void {
        $this->appCtxData->getBeanProvider()->registerInternalBean(
            $wServer,
            WinterServer::class,
            true
        );
    }

    protected function buildAsyncPlatform(WinterServer $wServer) {
        $appCtx = $this->applicationContext;
        $appCtx->addClass(AsyncQueueStoreManager::class);
        $appCtx->addClass(AsyncTaskPoolExecutor::class);

        /** @var AsyncTaskPoolExecutor $executor */
        $executor = $appCtx->beanByClass(AsyncTaskPoolExecutor::class);
        /** @var AsyncQueueStoreManager $queueManager */
        $queueManager = $appCtx->beanByClass(AsyncQueueStoreManager::class);

        $this->setDefaultTaskProperties($executor);

        if ($executor->getArgsSize() < AsyncTaskPoolExecutor::ARG_SIZE) {
            $executor->setArgsSize(AsyncTaskPoolExecutor::ARG_SIZE);
        }

        for ($workerId = 1; $workerId <= $executor->getPoolSize(); $workerId++) {
            $queueManager->addQueueStoreDefault($workerId);
            $asyncPs = new AsyncWorkerProcess($wServer, $appCtx, $executor, $workerId);
            $wServer->addProcess($asyncPs);
        }
    }

    protected function setDefaultTaskProperties(TaskPoolExecutor $executor): void {

        if ($executor->getPoolSize() < 1) {
            $executor->setPoolSize(1);
        }

        if ($executor->getQueueCapacity() < 10) {
            $executor->setQueueCapacity(10);
        }
    }

    protected function buildScheduledPlatform(WinterServer $wServer) {
        $appCtx = $this->applicationContext;
        $appCtx->addClass(ScheduledTaskPoolExecutor::class);

        /** @var ScheduledTaskPoolExecutor $executor */
        $executor = $appCtx->beanByClass(ScheduledTaskPoolExecutor::class);
        $this->setDefaultTaskProperties($executor);

        $maxWait = (int)($wServer->getServerArg('max_wait_time') ?? 3);
        $defaults = SchedulingDefaults::fromProperties($this->appCtxData->getPropertyContext(), max(1, $maxWait));
        $executor->setDefaults($defaults);
        if ($defaults->shutdownGraceSeconds >= $defaults->maxWaitTime) {
            self::logWarning('winter.task.scheduling.shutdownGraceSeconds (' . $defaults->shutdownGraceSeconds
                . ') is not below server max_wait_time (' . $defaults->maxWaitTime . '): the scheduler may be killed '
                . 'before the grace ends; raise server.swoole.max_wait_time');
        }
        $wServer->getPidManager()->setSchedulerGraceSeconds($defaults->shutdownGraceSeconds);

        for ($workerId = 1; $workerId <= $executor->getPoolSize(); $workerId++) {
            $schPs = new ScheduleWorkerProcess($wServer, $appCtx, $executor, $workerId);
            $wServer->addProcess($schPs);
        }

        $this->buildScheduledRegistry($executor);
    }

    /**
     * Built in the master before the server starts (doc 05 §8): parse every
     * cron, resolve defaults, check each onePodOnly lock manager is a defined
     * bean (a map lookup: nothing is instantiated, no I/O), then enqueue.
     */
    protected function buildScheduledRegistry(ScheduledTaskPoolExecutor $executor): void {
        $classes = $this->appCtxData->getResources()->getClassesByAttribute(Scheduled::class);
        $prop = $this->appCtxData->getPropertyContext();
        $registry = $executor->getRegistry();
        $this->appCtxData->getBeanProvider()->registerInternalBean($registry, ScheduledTaskRegistry::class, false);

        // getClassesByAttribute() returns the SAME class resource once
        // per annotated method, so without dedupe N #[Scheduled]
        // methods register N*N rows and overflow the shared schedule
        // table (observed: 9 ticks -> 81 rows on a 50-row table).
        $seen = [];
        foreach ($classes as $clsRes) {
            $clsName = $clsRes->getClass()->getName();
            if (isset($seen[$clsName])) {
                continue;
            }
            $seen[$clsName] = true;
            foreach ($clsRes->getMethods() as $methodRes) {
                /** @var Scheduled $attr */
                $attr = $methodRes->getAttribute(Scheduled::class);
                if ($attr == null) {
                    continue;
                }
                $attr->setPropertyValues($prop);
                $def = ScheduledTaskDefinition::fromAttribute($registry->nextId(), $attr, $clsName,
                    $methodRes->getMethod()->getName(), $executor->getDefaults());
                if ($def === null) {
                    continue;
                }
                if ($def->onePodOnly) {
                    self::assertLockManagerDefined($this->applicationContext, $def);
                }
                $executor->enqueueDefinition($def);
            }
        }
    }

    /** onePodOnly lock manager: a definition lookup only, so a typo fails before the server listens. */
    public static function assertLockManagerDefined(ApplicationContext $ctx, ScheduledTaskDefinition $def): void {
        $name = $def->lockManager;
        if ($ctx->hasBeanByName($name) || (class_exists($name) || interface_exists($name)) && $ctx->hasBeanByClass($name)) {
            return;
        }
        throw new AnnotationException("Annotation #[Scheduled], onePodOnly lock manager '$name' is not a bean "
            . $def->className . '::' . $def->methodName)->withWinterErrorCode(CronError::LOCK_MANAGER_NOT_BEAN);
    }

    /**
     * 2.4+: outbox relay processes when the outbox is on and a durable
     * listener exists. Stopped gracefully; killAll() waits for them.
     */
    protected function buildOutboxRelay(WinterServer $wServer): void {
        $ctx = $this->applicationContext;
        /** @var EventsConfig $config */
        $config = $ctx->beanByClass(EventsConfig::class);
        /** @var EventListenerRegistry $registry */
        $registry = $ctx->beanByClass(EventListenerRegistry::class);
        if (!$config->outboxEnabled || !$config->relayEnabled || $config->relayProcesses < 1 || !$registry->hasDurable()) {
            return;
        }
        $maxWait = max(1, (int)($wServer->getServerArg('max_wait_time') ?? 3));
        $grace = max(0, $maxWait - 1);
        $wServer->getPidManager()->setRelayGraceSeconds($grace);
        $store = new OutboxStore($config->dataSource !== ''
            ? $ctx->beanByName($config->dataSource) : $ctx->beanByClass(DataSource::class), $config);
        $relay = new OutboxRelay($ctx, $registry, $store, $config);
        for ($i = 1; $i <= $config->relayProcesses; $i++) {
            $wServer->addProcess(new OutboxRelayProcess($wServer, $ctx, $relay, $config, $i, $grace));
        }
        self::logInfo('Outbox relay: ' . $config->relayProcesses . ' process(es) for ' . count($registry->durableIds())
            . ' durable listener(s)');
    }

    protected function buildKvStore(WinterServer $wServer): void {
        $prop = $this->appCtxData->getPropertyContext();
        $port = $prop->getInt('winter.kv.port', 0);
        $address = $prop->getStr('winter.kv.address', '');
        $token = $prop->getStr('winter.kv.token', v4());
        $diskPath = $prop->getStr('winter.kv.diskPath', '');
        $phpBinary = $prop->getStr('winter.phpBinary', '');
        if ($port <= 0) {
            return;
        }
        $config = new KvConfig(
            $token,
            $port,
            $address ?: null,
            $phpBinary ?: null,
            $diskPath
        );

        $kvTpl = new KvClient($config);
        $this->appCtxData->getBeanProvider()->registerInternalBean(
            $kvTpl,
            KvTemplate::class,
            false
        );
        $this->appCtxData->getBeanProvider()->registerInternalBean(
            new KvAdapter($kvTpl),
            KvAdapter::class,
            false
        );

        $kvPs = new KvServerProcess($wServer, $this->applicationContext, $config);
        $wServer->addProcess($kvPs);
    }

    protected function buildQueueStore(WinterServer $wServer): void {
        $prop = $this->appCtxData->getPropertyContext();
        $port = $prop->getInt('winter.queue.port', 0);
        $address = $prop->getStr('winter.queue.address', '');
        $token = $prop->getStr('winter.queue.token', v4());
        $diskPath = $prop->getStr('winter.kv.diskPath', '');
        $phpBinary = $prop->getStr('winter.phpBinary', '');
        if ($port <= 0) {
            return;
        }
        $config = new QueueConfig(
            $token,
            $port,
            $address ?: null,
            $phpBinary ?: null,
            $diskPath
        );

        $this->appCtxData->getBeanProvider()->registerInternalBean(
            new QueueClient($config),
            QueueSharedTemplate::class,
            false
        );

        $ps = new QueueServerProcess($wServer, $this->applicationContext, $config);
        $wServer->addProcess($ps);
    }

    protected function beginDaemonThreads(WinterServer $wServer): void {
        $daemonClasses = $this->resources->getClassesByAttribute(DaemonThread::class);
        /** @var ClassResource[] $resources */
        $resources = [];
        foreach ($daemonClasses as $clsRes) {
            /** @var ClassResource $clsRes */
            $resources[$clsRes->getClass()->getName()] = $clsRes;
        }

        foreach ($resources as $resource) {
            /** @var DaemonThread $daemon */
            $daemon = $resource->getAttribute(DaemonThread::class);
            if ($daemon->coreSize <= 0) {
                continue;
            }
            for ($i = 0; $i < $daemon->coreSize; $i++) {
                $ps = $resource->getClass()->newInstance($wServer, $this->applicationContext, $i);
                self::logInfo('Starting DaemonThread ' . $ps::class);
                $wServer->addProcess($ps);
            }
        }
    }
}
