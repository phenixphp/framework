<?php

declare(strict_types=1);

namespace Phenix\Queue;

use Amp\Future;
use Amp\Parallel\Worker as ParallelWorker;
use Amp\Parallel\Worker\Execution;
use Amp\Parallel\Worker\WorkerPool;
use Amp\TimeoutCancellation;
use Exception;
use Phenix\App;
use Phenix\Facades\Log;
use Phenix\Queue\Contracts\TaskState;
use Phenix\Tasks\QueuableTask;
use Phenix\Tasks\Result;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function sprintf;

class Worker
{
    protected bool $shouldQuit = false;

    protected bool $paused = false;

    protected int $processedTasks = 0;

    protected int $failedTasks = 0;

    protected float $startTime;

    public function __construct(
        protected QueueManager $queueManager
    ) {
        $this->startTime = microtime(true);
    }

    public function sleep(int $seconds): void
    {
        sleep($seconds);
    }

    public function runOnce(string $connectionName, string $queueName, WorkerOptions $options, OutputInterface|null $output = null): void
    {
        if ($options->chunkProcessing) {
            $tasks = $this->queueManager->popChunk($options->chunkSize, $queueName);

            if (! empty($tasks)) {
                $this->processTaskChunk($tasks, $options, $output);
            }
        } else {
            $task = $this->getNextTask($connectionName, $queueName);

            if ($task !== null) {
                $this->processTask($task, $options, $output);
            }
        }
    }

    public function daemon(string $connectionName, string $queueName, WorkerOptions $options, OutputInterface|null $output = null): void
    {
        Log::info('Worker daemon started', [
            'connection' => $connectionName,
            'queues' => $queueName,
            'pid' => getmypid(),
        ]);

        if ($this->supportsAsyncSignals()) {
            $this->listenForSignals();
        }

        while (true) {
            if ($this->shouldQuit) {
                $this->logWorkerStopping();

                break;
            }

            if ($this->handlePause($options)) {
                continue;
            }

            $method = $options->chunkProcessing ? 'processChunks' : 'processSingle';

            $this->{$method}($connectionName, $queueName, $options, $output);

            if ($options->once) {
                break;
            }
        }

        $this->logWorkerStats();
    }

    protected function handlePause(WorkerOptions $options): bool
    {
        if (! $this->paused) {
            return false;
        }

        $this->sleep($options->sleep);

        return true;
    }

    protected function processChunks(string $connectionName, string $queueName, WorkerOptions $options, OutputInterface|null $output = null): void
    {
        $this->queueManager->setConnectionName($connectionName);

        $tasks = $this->queueManager->popChunk($options->chunkSize, $queueName);

        if (empty($tasks)) {
            $this->queueManager->driver()->getStateManager()->cleanupExpiredReservations();

            $this->sleep($options->sleep);

            return;
        }

        $this->processTaskChunk($tasks, $options, $output);
    }

    protected function processSingle(string $connectionName, string $queueName, WorkerOptions $options, OutputInterface|null $output = null): void
    {
        $task = $this->getNextTask($connectionName, $queueName);

        if ($task === null) {
            $this->queueManager->driver()->getStateManager()->cleanupExpiredReservations();

            $this->sleep($options->sleep);

            return;
        }

        $this->processTask($task, $options, $output);
    }

    protected function processTask(QueuableTask $task, WorkerOptions $options, OutputInterface|null $output = null): void
    {
        $stateManager = $this->queueManager->driver()->getStateManager();

        $this->writeOutput($output, sprintf(
            '<info>Processing %s (queue=%s, attempt=%d)</info>',
            $task::class,
            $task->getQueueName() ?? 'default',
            $task->getAttempts(),
        ));

        try {
            $result = $task->output();
        } catch (Throwable $exception) {
            $this->writeOutput($output, sprintf('<error>Fail processing of %s: %s</error>', $task::class, $exception->getMessage()));

            $this->handleFailedTask($task, $exception, $stateManager, $options);

            $stateManager->cleanupExpiredReservations();

            return;
        }

        if ($result->isSuccess()) {
            $stateManager->complete($task);

            $this->processedTasks++;

            $this->writeOutput($output, sprintf('<info>Processed %s</info>', $task::class));
        } else {
            $exception = new Exception($result->message() ?? 'Task failed');

            $this->writeOutput($output, sprintf('<error>Fail processing of %s: %s</error>', $task::class, $exception->getMessage()));

            $this->handleFailedTask($task, $exception, $stateManager, $options);
        }

        $stateManager->cleanupExpiredReservations();
    }

    /**
     * @param array<int, QueuableTask> $tasks
     */
    protected function processTaskChunk(array $tasks, WorkerOptions $options, OutputInterface|null $output = null): void
    {
        $stateManager = $this->queueManager->driver()->getStateManager();

        foreach ($tasks as $task) {
            $this->writeOutput($output, sprintf(
                '<info>Processing %s (queue=%s, attempt=%d)</info>',
                $task::class,
                (string) $task->getQueueName(),
                $task->getAttempts(),
            ));
        }

        $executions = array_map(
            function (QueuableTask $task): Execution {
                /** @var WorkerPool $pool */
                $pool = App::make(WorkerPool::class);

                $timeout = new TimeoutCancellation($task->getTimeout());

                $task->captureEnvironment();

                return $pool->submit($task, $timeout);
            },
            $tasks
        );

        /** @var array{array<int, Throwable>, array<int, Result>} $settled */
        $settled = Future\awaitAll(array_map(
            fn (ParallelWorker\Execution $e): Future => $e->getFuture(),
            $executions,
        ));
        [$errors, $results] = $settled;

        foreach ($tasks as $index => $task) {
            if (isset($errors[$index])) {
                $exception = $errors[$index];

                $this->writeOutput($output, sprintf('<error>danger: %s failed — %s</error>', $task::class, $exception->getMessage()));

                $this->handleFailedTask($task, $exception, $stateManager, $options);

                continue;
            }

            $result = $results[$index];

            if ($result->isSuccess()) {
                $stateManager->complete($task);

                $this->processedTasks++;

                $this->writeOutput($output, sprintf('<info>success: %s processed</info>', $task::class));
            } else {
                $exception = new Exception($result->message() ?? 'Task failed');

                $this->writeOutput($output, sprintf('<error>danger: %s failed — %s</error>', $task::class, $exception->getMessage()));

                $this->handleFailedTask($task, $exception, $stateManager, $options);
            }
        }

        $stateManager->cleanupExpiredReservations();
    }

    protected function handleFailedTask(
        QueuableTask $task,
        Throwable $e,
        TaskState $stateManager,
        WorkerOptions $options
    ): void {
        $this->failedTasks++;

        $maxTries = $task->getMaxTries() ?? $options->maxTries;

        if ($task->getAttempts() < $maxTries) {
            $stateManager->retry($task, $options->retryDelay);
            $driver = $this->queueManager->driver();

            if ($driver instanceof ParallelQueue) {
                $driver->requeue($task);
            }
        } else {
            $stateManager->fail($task, $e);
        }
    }

    private function writeOutput(OutputInterface|null $output, string $message): void
    {
        try {
            $output?->writeln($message);
        } catch (Throwable) {
            // Console output must not interrupt task state transitions.
        }
    }

    protected function logWorkerStopping(): void
    {
        Log::info('Worker stopping gracefully', [
            'processed_tasks' => $this->processedTasks,
            'failed_tasks' => $this->failedTasks,
            'uptime' => round(microtime(true) - $this->startTime, 2),
        ]);
    }

    protected function logWorkerStats(): void
    {
        $uptime = microtime(true) - $this->startTime;
        $throughput = $this->processedTasks > 0 ? round($this->processedTasks / $uptime, 2) : 0;

        Log::info('Worker statistics', [
            'processed_tasks' => $this->processedTasks,
            'failed_tasks' => $this->failedTasks,
            'success_rate' => $this->processedTasks > 0 ? round(($this->processedTasks - $this->failedTasks) / $this->processedTasks * 100, 2) : 0,
            'uptime' => round($uptime, 2),
            'throughput' => $throughput,
            'memory_peak' => memory_get_peak_usage(true),
        ]);
    }

    protected function listenForSignals(): void
    {
        pcntl_async_signals(true);

        pcntl_signal(SIGQUIT, fn () => $this->shouldQuit = true);
        pcntl_signal(SIGTERM, fn () => $this->shouldQuit = true);
        pcntl_signal(SIGUSR2, fn () => $this->paused = true);
        pcntl_signal(SIGCONT, fn () => $this->paused = false);
    }

    protected function supportsAsyncSignals(): bool
    {
        return extension_loaded('pcntl');
    }

    protected function getNextTask(string $connectionName, string $queueName): QueuableTask|null
    {
        $this->queueManager->setConnectionName($connectionName);

        $queues = explode(',', $queueName);

        foreach ($queues as $queue) {
            $task = $this->queueManager->pop(trim($queue));

            if ($task !== null) {
                return $task;
            }
        }

        return null;
    }
}
