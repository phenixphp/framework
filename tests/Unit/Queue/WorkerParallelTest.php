<?php

declare(strict_types=1);

use Amp\DeferredFuture;
use Amp\Future;
use Amp\Parallel\Worker\Execution;
use Amp\Parallel\Worker\WorkerPool;
use Phenix\Facades\Config;
use Phenix\Queue\Constants\QueueDriver;
use Phenix\Queue\ParallelQueue;
use Phenix\Queue\QueueManager;
use Phenix\Queue\StateManagers\MemoryTaskState;
use Phenix\Queue\Worker;
use Phenix\Queue\WorkerOptions;
use Phenix\Runtime\Log;
use Phenix\Tasks\QueuableTask;
use Phenix\Tasks\Result;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Unit\Tasks\Internal\BadTask;
use Tests\Unit\Tasks\Internal\BasicQueuableTask;

beforeEach(function () {
    Config::set('queue.default', QueueDriver::PARALLEL->value);
});

it('processes a successful task', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queueManager->expects($this->once())
        ->method('pop')
        ->with('default')
        ->willReturn(new BasicQueuableTask());

    $worker = new Worker($queueManager);

    $worker->runOnce('default', 'default', new WorkerOptions());
});

it('retries a task when execution throws before returning a result', function (): void {
    $task = $this->getMockBuilder(BasicQueuableTask::class)->onlyMethods(['output'])->getMock();
    $task->method('output')->willThrowException(new RuntimeException('bootstrap failed'));
    $state = $this->createMock(MemoryTaskState::class);
    $state->expects($this->once())->method('retry')->with($task, 0);
    $state->expects($this->once())->method('cleanupExpiredReservations');

    $queue = new ParallelQueue(stateManager: $state);

    $manager = $this->getMockBuilder(QueueManager::class)->disableOriginalConstructor()->getMock();
    $manager->method('pop')->willReturn($task);
    $manager->method('driver')->willReturn($queue);

    (new Worker($manager))->runOnce('default', 'default', new WorkerOptions(retryDelay: 0));
});

it('requeues failed in-memory tasks and respects the retry delay and attempt limit', function (): void {
    $task = $this->getMockBuilder(BasicQueuableTask::class)->onlyMethods(['output'])->getMock();

    $task->expects($this->exactly(2))->method('output')->willReturn(Result::failure(message: 'failed'));

    $queue = new ParallelQueue();
    $queue->push($task);
    $queue->stop();
    $manager = $this->getMockBuilder(QueueManager::class)->disableOriginalConstructor()->getMock();
    $manager->method('driver')->willReturn($queue);
    $manager->method('pop')->willReturnCallback(fn ($name) => $queue->pop($name));
    $worker = new Worker($manager);
    $options = new WorkerOptions(maxTries: 2, retryDelay: 60);

    $worker->runOnce('default', 'default', $options);

    expect($task->getAttempts())->toBe(1);

    expect($queue->size())->toBe(1);

    expect($queue->pop('default'))->toBeNull();

    $queue->getStateManager()->retry($task, 0);
    $worker->runOnce('default', 'default', $options);

    expect($task->getAttempts())->toBe(2);

    expect($queue->size())->toBe(0);

});

it('handles failures even when console output throws', function (): void {
    $task = $this->getMockBuilder(BasicQueuableTask::class)->onlyMethods(['output'])->getMock();
    $task->method('output')->willThrowException(new RuntimeException('bootstrap failed'));
    $state = $this->createMock(MemoryTaskState::class);

    $state->expects($this->once())->method('retry')->with($task, 0);

    $state->expects($this->once())->method('cleanupExpiredReservations');

    $queue = new ParallelQueue(stateManager: $state);
    $manager = $this->getMockBuilder(QueueManager::class)->disableOriginalConstructor()->getMock();
    $manager->method('pop')->willReturn($task);
    $manager->method('driver')->willReturn($queue);
    $output = $this->createMock(OutputInterface::class);
    $output->method('writeln')->willThrowException(new RuntimeException('console failed'));

    (new Worker($manager))->runOnce('default', 'default', new WorkerOptions(retryDelay: 0), $output);
});

it('preserves the original terminal exception when console output throws', function (): void {
    $exception = new RuntimeException('bootstrap failed');
    $task = $this->getMockBuilder(BasicQueuableTask::class)->onlyMethods(['output'])->getMock();
    $task->setAttempts(1);
    $task->method('output')->willThrowException($exception);
    $state = $this->createMock(MemoryTaskState::class);

    $state->expects($this->once())->method('fail')->with($task, $exception);

    $state->expects($this->once())->method('cleanupExpiredReservations');

    $queue = new ParallelQueue(stateManager: $state);
    $manager = $this->getMockBuilder(QueueManager::class)->disableOriginalConstructor()->getMock();
    $manager->method('pop')->willReturn($task);
    $manager->method('driver')->willReturn($queue);
    $output = $this->createMock(OutputInterface::class);
    $output->method('writeln')->willThrowException(new RuntimeException('console failed'));

    (new Worker($manager))->runOnce('default', 'default', new WorkerOptions(maxTries: 1), $output);
});

it('handles a rejected execution and a successful execution in the same chunk', function (): void {
    $failed = new BasicQueuableTask();
    $successful = new BasicQueuableTask();
    $error = new RuntimeException('bootstrap failed');
    $state = $this->createMock(MemoryTaskState::class);
    $state->expects($this->once())->method('retry')->with($failed, 0);
    $state->expects($this->once())->method('complete')->with($successful);
    $state->expects($this->once())->method('cleanupExpiredReservations');
    $queue = new ParallelQueue(stateManager: $state);
    $manager = $this->getMockBuilder(QueueManager::class)->disableOriginalConstructor()->getMock();
    $manager->method('popChunk')->willReturn([$failed, $successful]);
    $manager->method('driver')->willReturn($queue);
    $pool = $this->createMock(WorkerPool::class);
    $pool->method('submit')->willReturnOnConsecutiveCalls(
        new Execution($failed, $this->getFakeChannel(), Future::error($error)),
        new Execution($successful, $this->getFakeChannel(), Future::complete(Result::success())),
    );
    $this->app->swap(WorkerPool::class, $pool);

    (new Worker($manager))->runOnce('default', 'default', new WorkerOptions(chunkProcessing: true, retryDelay: 0));
});

it('acknowledges each completed task without waiting for the rest of the chunk', function (): void {
    $fast = new BasicQueuableTask();
    $slow = new BasicQueuableTask();
    $pending = new DeferredFuture();
    $state = $this->createMock(MemoryTaskState::class);

    $state->expects($this->exactly(2))->method('complete')->willReturnCallback(function ($task) use ($fast, $pending): void {
        if ($task === $fast) {
            expect($pending->getFuture()->isComplete())->toBeFalse();

            $pending->complete(Result::success());
        }
    });

    $state->expects($this->once())->method('cleanupExpiredReservations');

    $queue = new ParallelQueue(stateManager: $state);
    $manager = $this->getMockBuilder(QueueManager::class)->disableOriginalConstructor()->getMock();
    $manager->method('popChunk')->willReturn([$fast, $slow]);
    $manager->method('driver')->willReturn($queue);
    $pool = $this->createMock(WorkerPool::class);
    $pool->method('submit')->willReturnOnConsecutiveCalls(
        new Execution($fast, $this->getFakeChannel(), Future::complete(Result::success())),
        new Execution($slow, $this->getFakeChannel(), $pending->getFuture()),
    );
    $this->app->swap(WorkerPool::class, $pool);

    (new Worker($manager))->runOnce('default', 'default', new WorkerOptions(chunkProcessing: true));
});

it('retries rejected in-memory chunk tasks even when output fails', function (): void {
    $task = new BasicQueuableTask();
    $queue = new ParallelQueue();
    $queue->push($task);
    $queue->stop();
    $manager = $this->getMockBuilder(QueueManager::class)->disableOriginalConstructor()->getMock();
    $manager->method('driver')->willReturn($queue);
    $manager->method('popChunk')->willReturnCallback(fn ($limit, $name) => $queue->popChunk($limit, $name));
    $pool = $this->createMock(WorkerPool::class);
    $pool->method('submit')->willReturnOnConsecutiveCalls(
        new Execution($task, $this->getFakeChannel(), Future::error(new RuntimeException('failed'))),
        new Execution($task, $this->getFakeChannel(), Future::complete(Result::success())),
    );
    $this->app->swap(WorkerPool::class, $pool);
    $output = $this->createMock(OutputInterface::class);
    $output->method('writeln')->willThrowException(new RuntimeException('console failed'));
    $worker = new Worker($manager);
    $options = new WorkerOptions(chunkProcessing: true, retryDelay: 0);

    $worker->runOnce('default', 'default', $options, $output);

    expect($task->getAttempts())->toBe(1);

    expect($queue->size())->toBe(1);

    $worker->runOnce('default', 'default', $options, $output);

    expect($task->getAttempts())->toBe(2);

    expect($queue->size())->toBe(0);

});

it('processes a successful task in long running process', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queueManager->expects($this->once())
        ->method('pop')
        ->with('custom-queue')
        ->willReturn(new BasicQueuableTask());

    $worker = new Worker($queueManager);

    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: true, sleep: 1));
});

it('processes a failed task and retries', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queueManager->expects($this->once())
        ->method('pop')
        ->with('custom-queue')
        ->willReturn(new BadTask());

    $worker = new Worker($queueManager);

    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: true, sleep: 1));
});

it('stop daemon when signal is received', function (): void {
    $logMock = $this->getMockBuilder(Log::class)
        ->disableOriginalConstructor()
        ->getMock();

    $logMock->expects($this->exactly(3))
        ->method('info')
        ->withConsecutive(
            [$this->equalTo('Worker daemon started')],
            [$this->equalTo('Worker stopping gracefully')],
            [$this->equalTo('Worker statistics')]
        );

    $this->app->swap(Log::class, $logMock);

    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $worker = new class ($queueManager) extends Worker {
        protected function listenForSignals(): void
        {
            $this->shouldQuit = true;
        }
    };

    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: true, sleep: 1));
});

it('pauses processing', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queueManager->expects($this->once())
        ->method('pop')
        ->with('custom-queue')
        ->willReturn(new BasicQueuableTask());

    $worker = new class ($queueManager) extends Worker {
        protected function listenForSignals(): void
        {
            $this->paused = true;
        }

        public function sleep(int $seconds): void
        {
            parent::sleep($seconds);

            $this->paused = false;
        }
    };

    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: true, sleep: 1));
});

it('sleeps when no task, then processes when a task becomes available', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queueManager->expects($this->exactly(2))
        ->method('pop')
        ->with('custom-queue')
        ->willReturnOnConsecutiveCalls(null, new BasicQueuableTask());

    $worker = new class ($queueManager) extends Worker {
        public array $sleepCalls = [];

        protected function supportsAsyncSignals(): bool
        {
            return false;
        }

        public function sleep(int $seconds): void
        {
            $this->sleepCalls[] = $seconds;
        }

        protected function processTask(QueuableTask $task, WorkerOptions $options, OutputInterface|null $output = null): void
        {
            parent::processTask($task, $options, $output);

            $this->shouldQuit = true; // Stop after processing the task
        }
    };

    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: false, sleep: 1));

    expect($worker->sleepCalls)->toHaveCount(1);
    expect($worker->sleepCalls[0])->toBe(1);
});

it('processes a chunk of tasks in parallel when enabled', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['popChunk','driver'])
        ->getMock();

    $task1 = new BasicQueuableTask();
    $task1->setQueueName('custom-queue');
    $task2 = new BasicQueuableTask();
    $task2->setQueueName('custom-queue');

    $queueManager->expects($this->once())
        ->method('popChunk')
        ->with(2, 'custom-queue')
        ->willReturn([$task1, $task2]);

    $parallelQueue = new ParallelQueue(queueName: 'custom-queue', stateManager: new MemoryTaskState());
    $queueManager->method('driver')->willReturn($parallelQueue);

    $worker = new Worker($queueManager);
    $output = new BufferedOutput();
    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: true, chunkProcessing: true, chunkSize: 2), $output);

    $buffer = $output->fetch();
    $this->assertStringContainsString('success: ' . BasicQueuableTask::class . ' processed', $buffer);
});

it('processes a chunk via runOnce when chunk mode enabled', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['popChunk','driver'])
        ->getMock();

    $task1 = new BasicQueuableTask();
    $task1->setQueueName('custom-queue');
    $task2 = new BasicQueuableTask();
    $task2->setQueueName('custom-queue');

    $queueManager->expects($this->once())
        ->method('popChunk')
        ->with(2, 'custom-queue')
        ->willReturn([$task1, $task2]);

    $parallelQueue = new ParallelQueue(queueName: 'custom-queue', stateManager: new MemoryTaskState());
    $queueManager->method('driver')->willReturn($parallelQueue);

    $worker = new Worker($queueManager);
    $output = new BufferedOutput();
    $worker->runOnce('default', 'custom-queue', new WorkerOptions(chunkProcessing: true, chunkSize: 2), $output);

    $buffer = $output->fetch();
    $this->assertStringContainsString('success: ' . BasicQueuableTask::class . ' processed', $buffer);
});

it('retries failing tasks in chunk mode', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['popChunk','driver'])
        ->getMock();

    $good = new BasicQueuableTask();
    $good->setQueueName('custom-queue');
    $bad = new BadTask();
    $bad->setQueueName('custom-queue');

    $queueManager->expects($this->once())
        ->method('popChunk')
        ->with(2, 'custom-queue')
        ->willReturn([$good, $bad]);

    $parallelQueue = new ParallelQueue(queueName: 'custom-queue', stateManager: new MemoryTaskState());
    $queueManager->method('driver')->willReturn($parallelQueue);

    $worker = new Worker($queueManager);
    $output = new BufferedOutput();
    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: true, chunkProcessing: true, chunkSize: 2, retryDelay: 2), $output);

    $buffer = $output->fetch();
    expect($buffer)->toContain('success: ' . BasicQueuableTask::class . ' processed');
    expect($buffer)->toContain('failed');
});

it('cleans up and sleeps when no tasks in chunk mode, then stops', function (): void {
    $queueManager = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queueManager->expects($this->once())
        ->method('popChunk')
        ->with(3, 'custom-queue')
        ->willReturn([]);

    $worker = new class ($queueManager) extends Worker {
        public array $sleepCalls = [];

        protected function supportsAsyncSignals(): bool
        {
            return false;
        }

        public function sleep(int $seconds): void
        {
            $this->sleepCalls[] = $seconds;
            $this->shouldQuit = true;
        }
    };

    $output = new BufferedOutput();

    $worker->daemon('default', 'custom-queue', new WorkerOptions(once: true, chunkProcessing: true, chunkSize: 3, sleep: 1), $output);

    expect($worker->sleepCalls)->toHaveCount(1);
    expect($worker->sleepCalls[0])->toBe(1);
});
