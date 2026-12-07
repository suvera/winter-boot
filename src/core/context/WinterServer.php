<?php
declare(strict_types=1);

namespace dev\winterframework\core\context;

use dev\winterframework\core\web\websocket\WebSocketConfig;
use dev\winterframework\io\server\ServerPidManager;
use dev\winterframework\io\server\WinterServerAdmin;
use dev\winterframework\util\Debug;
use dev\winterframework\stereotype\web\WebSocketController;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\util\SocketUtil;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\HTTP\Server;
use Swoole\Process;
use Swoole\Server\Port;
use Throwable;
use Error;

class WinterServer {
    use Wlf4p;

    protected Server $server;

    protected array $serverArgs = [];

    protected static array $defaultServerArgs = [
        'reload_async' => false,
        'max_wait_time' => 3, // seconds
        /**
         * A worker process is restarted to avoid memory leak when receiving
         *      max_request + rand(0, max_request_grace) requests.
         * max_request is 0 which means there is no limit of the max requests.
         */
        'max_request' => 0,
    ];

    /**
     * @var callable[][]
     */
    protected array $eventCallbacks = [];

    /**
     * @var WinterTable[]
     */
    protected array $scheduledTables = [];
    private string $address;
    private int $port;
    protected static bool $processSignalsRegistered = false;
    /** Intentionally static: one server per process; holds no request state. */
    protected static ?self $instance = null;
    protected static bool $started = false;
    protected WinterServerAdmin $adminHandler;
    protected ServerPidManager $pidManager;
    protected bool $webSocket = false;

    public function __construct(
        private ApplicationContext $appCtx,
        private ApplicationContextData $appCtxData
    ) {

        [$this->address, $this->port] = self::listenAddress($this->appCtxData->getPropertyContext());

        // A WebSocket server is an HTTP server too (same port, same routes);
        // without a #[WebSocketController] nothing changes.
        $this->webSocket = self::webSocketEnabled($this->appCtxData);
        $this->server = $this->webSocket
            ? new \Swoole\WebSocket\Server($this->address, $this->port)
            : new Server($this->address, $this->port);
        $this->pidManager = new ServerPidManager($this->appCtx);
        $this->adminHandler = new WinterServerAdmin($this->appCtx, $this->pidManager);
        self::$instance = $this;
    }

    /**
     * server.address / server.port as Swoole's typed arguments: a
     * "$env.PORT" reference resolves to a string, which Swoole's int $port
     * rejects under strict_types.
     *
     * @return array{0: string, 1: int}
     */
    /** 2.4+: whether this process started a server (test boots refuse to run inside one). */
    public static function isStarted(): bool {
        return self::$started;
    }

    public static function listenAddress(PropertyContext $prop): array {
        return [$prop->getStr('server.address', '127.0.0.1'), $prop->getInt('server.port', 8080)];
    }

    /**
     * server.websocket.enabled, or (when unset) whether the application has
     * a #[WebSocketController].
     */
    public static function webSocketEnabled(ApplicationContextData $data): bool {
        return WebSocketConfig::isEnabled(
            $data->getPropertyContext(),
            $data->getResources()->hasAttribute(WebSocketController::class)
        );
    }

    public function isWebSocket(): bool {
        return $this->webSocket;
    }

    public function addPid(string $id, int $pid, int $psType): void {
        $this->pidManager->addPid($id, $pid, $psType);
    }

    public function getPidManager(): ServerPidManager {
        return $this->pidManager;
    }

    public function getAppCtx(): ApplicationContext {
        return $this->appCtx;
    }

    public function getAppCtxData(): ApplicationContextData {
        return $this->appCtxData;
    }

    public function getServer(): Server {
        return $this->server;
    }

    public function setServer(Server $server): WinterServer {
        $this->server = $server;
        return $this;
    }

    public function isServerStarted(): bool {
        return SocketUtil::isPortOpened($this->address, $this->port, 2);
    }

    public function getServerArgs(): array {
        return $this->serverArgs;
    }

    public function setServerArgs(array $serverArgs): WinterServer {
        $this->serverArgs = $serverArgs;
        return $this;
    }

    public function addServerArg(string $name, mixed $value): WinterServer {
        $this->serverArgs[$name] = $value;
        return $this;
    }

    public function getServerArg(string $name): mixed {
        return $this->serverArgs[$name] ?? null;
    }

    public function getScheduledTables(): array {
        return $this->scheduledTables;
    }

    public function addScheduledTable(int $workerId, WinterTable $table): WinterServer {
        $this->scheduledTables[$workerId] = $table;
        return $this;
    }

    public function getScheduledTable(int $workerId): ?WinterTable {
        return $this->scheduledTables[$workerId] ?? null;
    }

    /**
     * Swoole event names are case-insensitive and on() keeps only the last
     * handler per event, so callbacks are grouped by the lower-cased name:
     * 'workerStart' and 'WorkerStart' must share one handler, not replace
     * each other. $first runs the callback before those already added (a
     * module callback may never return, e.g. a worker loop).
     */
    public function addEventCallback(string $eventName, callable $callback, bool $first = false): void {
        $key = strtolower($eventName);
        if (!isset($this->eventCallbacks[$key])) {
            $this->eventCallbacks[$key] = [];
        }
        if ($first) {
            array_unshift($this->eventCallbacks[$key], $callback);
        } else {
            $this->eventCallbacks[$key][] = $callback;
        }
    }

    protected function registerEventCallbacks(): void {
        foreach ($this->eventCallbacks as $eventName => $callbacks) {
            $this->server->on($eventName, function (...$args) use ($callbacks, $eventName) {
                foreach ($callbacks as $callback) {
                    $callback(...$args);
                }
            });
        }
    }

    public function addListener(string $host, int|string $port, string|int $socket_type): bool|Port {
        return $this->server->listen($host, $port, $socket_type);
    }

    public function addProcess(Process $process): bool {
        $val = $this->server->addProcess($process);
        return boolval($val);
    }

    public function start(): void {
        // Prevent multiple starts which cause Swoole event-loop recreation errors
        if (self::$started) {
            self::logInfo('WinterServer already started, skipping');
            return;
        }
        self::$started = true;
        self::logInfo('Starting ' . ($this->webSocket ? 'Http+WebSocket' : 'Http') . " server on $this->address:$this->port, pid:" . getmypid());
        
        $this->serverArgs = array_merge(self::$defaultServerArgs, $this->serverArgs);
        $this->server->set($this->getServerArgs());
        
        // Prepend signal registration to 'start' event callbacks so it runs
        // BEFORE posix_setpgid() in other callbacks. posix_setpgid() changes
        // the process group, which disconnects the master from terminal signals.
        // Only the master process registers signal handlers — the manager and
        // workers should NOT, otherwise they race with the master on Ctrl+C.
        $signalCb = function (Server $server) {
            self::registerProcessSignals();
            ServerPidManager::registerProcessSignals();
        };
        $this->addEventCallback('start', $signalCb, true);

        // Register event callbacks before start
        $this->registerEventCallbacks();

        // Set up admin listener
        $this->beginAdmin();

        // Start the server
        $this->server->start();
    }

    protected function beginAdmin(): void {
        $port = $this->appCtx->getPropertyInt('server.admin.port', 0);
        if (!$port) {
            return;
        }
        // WB-008: never listen for admin shutdown without a token configured.
        if (!$this->adminHandler->hasAuth()) {
            self::logError('server.admin.port is set but no admin token is configured; admin listener disabled');
            return;
        }
        /** @var Port $servPort */
        $servPort = @$this->server->listen('127.0.0.1', $port, SWOOLE_SOCK_TCP);
        if ($this->webSocket) {
            // Added ports inherit the WebSocket protocol; the admin port stays plain HTTP.
            $servPort->set(['open_websocket_protocol' => false, 'open_http_protocol' => true]);
        }

        $servPort->on('Request', function (Request $request, Response $response) {
            $this->adminHandler->serveRequest($request, $response);
        });
    }

    public static function onProcessSignal(int $signal): void {
        // If we have a server instance, perform graceful shutdown
        if (self::$instance !== null) {
            self::$instance->shutdown("Received signal $signal", null);
        }
        // Ensure the process exits
        exit(0);
    }

    public static function registerProcessSignals(): void {
        if (self::$processSignalsRegistered) {
            return;
        }
        // Only register SIGINT (Ctrl+C). SIGTERM is already owned by Swoole internally.
        if (class_exists('Swoole\Process')) {
            Process::signal(SIGINT, function (int $signal) {
                self::onProcessSignal($signal);
            });
        }
        self::$processSignalsRegistered = true;
    }

    public function shutdown(?string $message = null, ?Throwable $ex = null): void {
        $msg = 'Shutting down the server ';
        if ($message) {
            $msg .= "$message\n";
        }
        if ($ex) {
            $msg .= $ex->getMessage() . "\n";
            $msg .= Debug::exceptionBacktrace($ex);
        }

        self::logError($msg);
        // Call Swoole's graceful shutdown first — this tells the manager and
        // workers to stop cleanly. Only fall back to forceful killAll() if
        // graceful shutdown doesn't complete in time.
        $this->server->shutdown();
        $this->pidManager->killAll();
    }

}
