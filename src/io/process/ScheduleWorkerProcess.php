<?php
declare(strict_types=1);

namespace dev\winterframework\io\process;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\WinterServer;
use dev\winterframework\core\context\WinterTable;
use dev\winterframework\task\scheduling\ScheduledTaskPoolExecutor;

class ScheduleWorkerProcess extends ServerWorkerProcess {

    protected ScheduledTaskPoolExecutor $executor;
    protected string|int $workerId;

    public function __construct(
        WinterServer $wServer,
        ApplicationContext $ctx,
        ScheduledTaskPoolExecutor $executor,
        string|int $workerId
    ) {
        parent::__construct($wServer, $ctx);
        $this->executor = $executor;
        $this->workerId = $workerId;

        $this->wServer->addScheduledTable(
            $this->workerId,
            $this->createWorkQueue()
        );
    }

    public function getExecutor(): ScheduledTaskPoolExecutor {
        return $this->executor;
    }

    public function getWorkerId(): int|string {
        return $this->workerId;
    }

    public function getProcessType(): int {
        return ProcessType::SCHED_WORKER;
    }

    public function getProcessId(): string {
        return 'sched-' . $this->workerId;
    }

    protected function run(): void {
        self::logInfo("Scheduling sch-worker-$this->workerId has started successfully! " . getmypid());

        $this->executor->resetInProgress((int)$this->workerId);
        $this->executor->validateLockManagers((int)$this->workerId);
        $this->installGracefulStop();

        while (!$this->isStopRequested()) {
            $this->executor->executeAll((int)$this->workerId);
            \Co\System::sleep(0.2); //200000);
        }

        $this->executor->drain($this->executor->getDefaults()->shutdownGraceSeconds);
        $this->finishGracefulStop();
        self::logInfo("Scheduling sch-worker-$this->workerId stopped");
    }

    protected function createWorkQueue(): WinterTable {
        $capacity = $this->executor->getQueueCapacity();
        $table = ScheduledTaskPoolExecutor::createTable($capacity);

        self::logInfo("Shared Scheduling Table Capacity: $capacity, Memory: "
            . $table->getTable()->getMemorySize() . ' bytes');

        return $table;
    }

}
