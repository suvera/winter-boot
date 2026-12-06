<?php
declare(strict_types=1);

namespace dev\winterframework\io\process;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\WinterServer;
use dev\winterframework\io\timer\IdleCheckRegistry;
use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\reflection\ref\RefProperty;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\util\log\Wlf4p;
use Swoole\Coroutine;
use Swoole\Process;
use Swoole\Timer;
use Throwable;
use function Swoole\Coroutine\run;

abstract class ServerWorkerProcess extends Process implements AttachableProcess {
    use Wlf4p;

    protected WinterServer $wServer;
    protected ApplicationContext $appCtx;
    protected Process $process;
    protected int $threadId;
    /** README P11: set by the SIGTERM/SIGINT handler of installGracefulStop(). */
    private bool $stopRequested = false;

    public function __construct(
        WinterServer $wServer,
        ApplicationContext $ctx,
        int $threadId = 0
    ) {
        $this->wServer = $wServer;
        $this->appCtx = $ctx;
        $this->threadId = $threadId;
        parent::__construct(
            $this,
        // $redirect_stdin_and_stdout = true/false,
        // $pipe_type = 0/1/2
        );
    }

    public final function getWServer(): WinterServer {
        return $this->wServer;
    }

    public final function getAppCtx(): ApplicationContext {
        return $this->appCtx;
    }

    public final function getProcess(): Process {
        return $this->process;
    }

    public function getThreadId(): int {
        return $this->threadId;
    }

    private function doAutoWired(): void {
        $cls = new RefKlass($this);

        $properties = $cls->getProperties();
        foreach ($properties as $property) {
            $attributes = $property->getAttributes(Autowired::class);
            if (!$attributes) {
                continue;
            }
            foreach ($attributes as $attribute) {
                /** @var Autowired $autoWired */
                $autoWired = $attribute->newInstance();
                $autoWired->init(RefProperty::getInstance($property));
                ReflectionUtil::performAutoWired($this->appCtx, $autoWired, $this);
            }
        }
    }

    public final function __invoke(Process $me): void {
        $this->process = $me;
        $myPid = getmypid();
        posix_setpgid($myPid, $this->wServer->getServer()->master_pid);
        $this->wServer->addPid($this->getProcessId(), $myPid, $this->getProcessType());

        Coroutine::set([
            'hook_flags' => SWOOLE_HOOK_ALL
        ]);

        $this->onProcessInvoke();

        /**
         * This is needed to run Timer to check idle connections
         */
        run(function () {
            /** @var IdleCheckRegistry $idleCheck */
            $idleCheck = $this->appCtx->beanByClass(IdleCheckRegistry::class);
            $idleCheck->initialize();

            try {
                $this->doAutoWired();
                $this->run();
            } catch (Throwable $e) {
                self::logException($e, 'Worker process ' . $this->getProcessId() . ' failed: ');
                $this->wServer->shutdown('Worker process ' . $this->getProcessId() . ' died: ' . $e->getMessage(), $e);
            }
        });

        // A graceful stop (README P11) ends with run() returning: return from
        // the process callback (the process then exits 0) instead of shutting
        // the server down. Never exit() here: Swoole still turns it into an
        // uncaught Swoole\ExitException in a user process.
        if ($this->stopRequested) {
            return;
        }
        // If run() completes or exits, stop server
        $this->wServer->shutdown('Worker process ' . $this->getProcessId() . ' exited unexpectedly');
        exit(1);
    }

    /**
     * Opt in to a graceful stop (README P11), called from run(): SIGTERM and
     * SIGINT set the stop flag and call onStopRequested() in the handler's
     * own coroutine. The handler never calls exit() (inside a coroutine that
     * throws Swoole\ExitException and skips other coroutines' finally blocks):
     * run() checks isStopRequested(), drains with a bound and returns, then
     * finishGracefulStop() lets Coroutine\run() return.
     */
    protected function installGracefulStop(): void {
        $handler = function (int $signal): void {
            if ($this->stopRequested) {
                return;
            }
            $this->stopRequested = true;
            self::logInfo('Process ' . $this->getProcessId() . ' stopping on signal ' . $signal);
            $this->onStopRequested($signal);
        };
        Process::signal(SIGTERM, $handler);
        Process::signal(SIGINT, $handler);
    }

    public function isStopRequested(): bool {
        return $this->stopRequested;
    }

    protected function onStopRequested(int $signal): void {
        // template
    }

    /** End of a graceful run(): drop the signal handlers and timers so Coroutine\run() can return. */
    protected function finishGracefulStop(): void {
        Process::signal(SIGTERM, null);
        Process::signal(SIGINT, null);
        Timer::clearAll();
    }

    protected function onProcessInvoke(): void {
        // template
    }

    abstract public function getProcessType(): int;

    abstract public function getProcessId(): string;

    abstract protected function run(): void;
}