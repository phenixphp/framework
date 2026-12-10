<?php

declare(strict_types=1);

namespace Phenix\Tasks;

use Amp\Future;
use Amp\Parallel\Worker\Execution;
use Amp\TimeoutCancellation;
use Phenix\Facades\Worker;
use Phenix\Tasks\Contracts\Task;
use Phenix\Tasks\Task as AppTask;

class WorkerPool extends AbstractWorker
{
    protected function prepareTask(Task $parallelTask): Execution
    {
        if ($parallelTask instanceof AppTask) {
            $parallelTask->captureEnvironment();
        }

        $timeout = new TimeoutCancellation($parallelTask->getTimeout());

        return Worker::submit($parallelTask, $timeout);
    }

    public static function submit(Task $parallelTask): Future
    {
        if ($parallelTask instanceof AppTask) {
            $parallelTask->captureEnvironment();
        }

        $timeout = new TimeoutCancellation($parallelTask->getTimeout());

        $execution = Worker::submit($parallelTask, $timeout);

        return $execution->getFuture();
    }
}
