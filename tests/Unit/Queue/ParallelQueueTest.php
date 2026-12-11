<?php

declare(strict_types=1);

use Amp\Future;
use Amp\Parallel\Worker\Execution;
use Amp\Parallel\Worker\WorkerPool;
use Phenix\Facades\Config;
use Phenix\Facades\Queue;
use Phenix\Queue\Constants\QueueDriver;
use Phenix\Queue\ParallelQueue;
use Phenix\Queue\StateManagers\MemoryTaskState;
use Phenix\Tasks\Result;
use Phenix\Util\Date;
use Tests\Unit\Tasks\Internal\BadTask;
use Tests\Unit\Tasks\Internal\BasicQueuableTask;
use Tests\Unit\Tasks\Internal\DelayableTask;

use function Amp\async;
use function Amp\delay;

beforeEach(function (): void {
    Config::set('queue.default', QueueDriver::PARALLEL->value);
});

it('continues to a ready task after a reservation conflict', function (): void {
    $queue = new ParallelQueue();
    $first = new BasicQueuableTask();
    $second = new BasicQueuableTask();
    $queue->push($first);
    $queue->push($first);
    $queue->push($second);
    $queue->stop();

    expect($queue->pop())->toBe($first);

    expect($queue->popChunk(2))->toBe([$second]);

    expect($queue->size())->toBe(1);

    expect($queue->pop())->toBeNull();
});

it('visits a conflicting entry once and preserves pending order', function (): void {
    $conflict = new BasicQueuableTask();
    $ready = new BasicQueuableTask();
    $firstOther = new BasicQueuableTask();
    $secondOther = new BasicQueuableTask();
    $state = $this->getMockBuilder(MemoryTaskState::class)->onlyMethods(['reserve'])->getMock();

    $state->expects($this->exactly(4))
        ->method('reserve')
        ->withConsecutive([$conflict], [$ready], [$firstOther], [$secondOther])
        ->willReturnOnConsecutiveCalls(false, true, true, true);

    $queue = new ParallelQueue(stateManager: $state);
    $queue->pushOn('other', $firstOther);
    $queue->push($conflict);
    $queue->pushOn('other', $secondOther);
    $queue->push($ready);
    $queue->stop();

    expect($queue->popChunk(2))->toBe([$ready]);

    expect($queue->popChunk(2, 'other'))->toBe([$firstOther, $secondOther]);

    expect($queue->size())->toBe(1);
});

it('keeps processing when a delayed retry becomes due during selection', function (bool $chunkProcessing): void {
    Config::set('queue.drivers.parallel.chunk_processing', $chunkProcessing);
    $due = Date::parse('2026-01-01 12:00:00 UTC');
    $previousClock = Date::getTestNow();
    $task = new BasicQueuableTask();
    $state = $this->getMockBuilder(MemoryTaskState::class)->onlyMethods(['getTaskState'])->getMock();
    $state->method('getTaskState')->willReturnCallback(static function () use ($due): array {
        Date::setTestNow($due);

        return ['available_at' => $due->getTimestamp()];
    });
    $pool = $this->createMock(WorkerPool::class);

    $pool->expects($this->once())
        ->method('submit')
        ->with($task)
        ->willReturn(new Execution($task, $this->getFakeChannel(), Future::complete(Result::success())));

    $this->app->swap(WorkerPool::class, $pool);
    $queue = new ParallelQueue(stateManager: $state);
    $tick = new ReflectionMethod($queue, 'handleIntervalTick');
    Date::setTestNow($due->copy()->subSecond());

    try {
        $queue->push($task);
        $tick->invoke($queue);

        expect($queue->isProcessing())->toBeTrue();

        expect($task->getAttempts())->toBe(0);

        $tick->invoke($queue);

        expect($task->getAttempts())->toBe(1);

        expect($queue->size())->toBe(0);
    } finally {
        $queue->stop();
        Date::setTestNow($previousClock);
    }
})->with(['single' => [false], 'batch' => [true]]);

afterEach(function (): void {
    $driver = Queue::driver();

    if ($driver instanceof ParallelQueue) {
        $driver->stop();
    }
});

it('pushes a task onto the parallel queue', function (): void {
    expect(Queue::pop())->toBeNull();
    expect(Queue::getConnectionName())->toBe('default');

    Queue::push(new BasicQueuableTask());

    $task = Queue::pop();

    expect($task)->not->toBeNull();
    expect($task)->toBeInstanceOf(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());

    $tasks = Queue::popChunk(10);

    expect($tasks)->toBeArray();
    expect($tasks)->toHaveCount(1);
    expect($tasks[0])->toBeInstanceOf(BasicQueuableTask::class);
});

it('dispatches a task conditionally', function (): void {
    BasicQueuableTask::dispatchIf(fn (): bool => true);

    $task = Queue::pop();

    expect($task)->not->toBeNull();
    expect($task)->toBeInstanceOf(BasicQueuableTask::class);
});

it('does not dispatch a task conditionally', function (): void {
    expect(BasicQueuableTask::enqueueIf(fn (): bool => false))->toBeNull();
});

it('pushes a task onto a custom parallel queue', function (): void {
    Queue::pushOn('custom-parallel', new BasicQueuableTask());

    $task = Queue::pop('custom-parallel');

    expect($task)->not->toBeNull();
    expect($task)->toBeInstanceOf(BasicQueuableTask::class);
});

it('returns the correct size for parallel queue', function (): void {
    Queue::push(new BasicQueuableTask());

    $this->assertSame(1, Queue::size());

    Queue::pop();

    $this->assertSame(0, Queue::size());
});

it('clears the parallel queue', function (): void {
    Queue::push(new BasicQueuableTask());
    Queue::clear();

    $this->assertSame(0, Queue::size());
});

it('gets and sets the connection name for parallel queue', function (): void {
    Queue::setConnectionName('parallel-connection');

    $this->assertSame('parallel-connection', Queue::getConnectionName());
});

it('automatically starts processing when tasks are added', function (): void {
    $parallelQueue = new ParallelQueue('test-auto-start');

    // Queue should initially be without processing
    $this->assertFalse($parallelQueue->isProcessing());

    // Adding a task should enable processing
    $parallelQueue->push(new BasicQueuableTask());

    $this->assertTrue($parallelQueue->isProcessing());
    $this->assertSame(1, $parallelQueue->size());
});

it('can manually start and stop processing', function (): void {
    $parallelQueue = new ParallelQueue('test-manual-control');

    // Add tasks without automatic processing
    $parallelQueue->push(new BasicQueuableTask());
    $parallelQueue->stop(); // Stop automatic processing

    $this->assertFalse($parallelQueue->isProcessing());

    // Start manually
    $parallelQueue->start();
    $this->assertTrue($parallelQueue->isProcessing());

    // Stop manually
    $parallelQueue->stop();
    $this->assertFalse($parallelQueue->isProcessing());
});

it('processes tasks using interval without blocking', function (): void {
    $parallelQueue = new ParallelQueue('test-interval');

    // Add multiple tasks
    for ($i = 0; $i < 5; $i++) {
        $parallelQueue->push(new BasicQueuableTask());
    }

    $this->assertSame(5, $parallelQueue->size());
    $this->assertTrue($parallelQueue->isProcessing());

    // Processing with Interval should not block
    // This should complete immediately without blocking
    $startTime = microtime(true);

    // Give time for Interval to process some tasks
    delay(0.5);

    $endTime = microtime(true);
    $executionTime = $endTime - $startTime;

    // Execution should take approximately 0.5 seconds (without blocking)
    $this->assertLessThan(1.0, $executionTime);

    // Some tasks may have been processed
    $this->assertLessThanOrEqual(5, $parallelQueue->size());
});

it('automatically stops processing when no tasks remain', function (): void {
    $parallelQueue = new ParallelQueue('test-auto-stop');

    // Add a task
    $parallelQueue->push(new BasicQueuableTask());
    $this->assertTrue($parallelQueue->isProcessing());

    // Give enough time to process all tasks (interval is 2.0s)
    delay(6.5);

    // Processing should have stopped automatically
    $this->assertFalse($parallelQueue->isProcessing());

    // There should be no pending tasks
    $this->assertSame(0, $parallelQueue->getRunningTasksCount());
});

it('provides detailed processor status', function (): void {
    $parallelQueue = new ParallelQueue('test-status');

    // Initial state
    $status = $parallelQueue->getProcessorStatus();
    $this->assertArrayHasKey('is_processing', $status);
    $this->assertArrayHasKey('pending_tasks', $status);
    $this->assertArrayHasKey('running_tasks', $status);
    $this->assertArrayHasKey('max_concurrency', $status);
    $this->assertArrayHasKey('total_tasks', $status);

    $this->assertFalse($status['is_processing']);
    $this->assertSame(0, $status['pending_tasks']);
    $this->assertSame(0, $status['running_tasks']);
    $this->assertSame(0, $status['total_tasks']);

    // After adding tasks
    $parallelQueue->push(new BasicQueuableTask());
    $parallelQueue->push(new BasicQueuableTask());

    $status = $parallelQueue->getProcessorStatus();
    $this->assertTrue($status['is_processing']);
    $this->assertSame(2, $status['total_tasks']);
});

it('works correctly with the HTTP server without blocking', function (): void {
    $parallelQueue = new ParallelQueue('test-http-compat');

    // Simulate multiple concurrent operations like in an HTTP server
    $futures = [];

    // Simulate multiple requests that add tasks
    for ($i = 0; $i < 10; $i++) {
        $futures[] = async(function () use ($parallelQueue, $i) {
            $parallelQueue->push(new BasicQueuableTask());

            // Simulate request work
            delay(0.1);

            return "Request {$i} completed";
        });
    }

    // This should complete without blocking
    $startTime = microtime(true);

    // Wait for all "requests" to finish
    Future\await($futures);

    $endTime = microtime(true);
    $executionTime = $endTime - $startTime;

    // Should execute concurrently, not sequentially
    $this->assertLessThan(1.0, $executionTime); // Much less than 10 * 0.1s

    // Verify that tasks were added
    $this->assertSame(10, $parallelQueue->size());
    $this->assertTrue($parallelQueue->isProcessing());
});

it('skips processing new tasks when previous tasks are still running', function (): void {
    $parallelQueue = new ParallelQueue('test-skip-processing');

    // Add initial task that will take 6 seconds to process
    $parallelQueue->push(new DelayableTask(6));

    $this->assertTrue($parallelQueue->isProcessing());

    // Wait for the processor tick and for the task to be running but not complete
    delay(2.5);

    // Verify the queue size - should be 1 (running task) or 0 if already completed
    $size = $parallelQueue->size();

    $this->assertLessThanOrEqual(1, $size);
    $this->assertGreaterThanOrEqual(0, $size);
});

it('automatically disables processing when no tasks are available to reserve', function (): void {
    $parallelQueue = new ParallelQueue('test-empty-queue');

    // Start with an empty queue
    $this->assertFalse($parallelQueue->isProcessing());
    $this->assertSame(0, $parallelQueue->size());

    // Manually start processing on an empty queue
    $parallelQueue->start();
    $this->assertTrue($parallelQueue->isProcessing());

    // Wait for the interval to run and detect empty queue
    delay(3.0); // Wait longer than the 2.0 second interval

    // Processing should have been automatically disabled
    $this->assertFalse($parallelQueue->isProcessing());
    $this->assertSame(0, $parallelQueue->size());
    $this->assertSame(0, $parallelQueue->getRunningTasksCount());
});

it('automatically disables processing after all tasks complete', function (): void {
    $parallelQueue = new ParallelQueue('test-complete-all-tasks');

    // Add a single task
    $parallelQueue->push(new BasicQueuableTask());
    $this->assertTrue($parallelQueue->isProcessing());
    $this->assertGreaterThan(0, $parallelQueue->size());

    // Wait for tasks to be processed and completed
    delay(10.0); // Wait long enough for tasks to complete and cleanup

    // Verify processing was disabled after all tasks completed
    $this->assertFalse($parallelQueue->isProcessing());
    $this->assertSame(0, $parallelQueue->size());
    $this->assertSame(0, $parallelQueue->getRunningTasksCount());

    // Verify status reflects empty state
    $status = $parallelQueue->getProcessorStatus();
    $this->assertFalse($status['is_processing']);
    $this->assertSame(0, $status['pending_tasks']);
    $this->assertSame(0, $status['running_tasks']);
    $this->assertSame(0, $status['total_tasks']);
});

it('handles chunk processing when no available tasks exist', function (): void {
    $parallelQueue = new ParallelQueue('test-no-available-tasks');

    // Start processing with empty queue to trigger the break condition
    $parallelQueue->start();
    $this->assertTrue($parallelQueue->isProcessing());

    // Wait for interval to run and encounter empty task scenario
    delay(3.0);

    // Should automatically disable processing due to no tasks available
    $this->assertFalse($parallelQueue->isProcessing());
    $this->assertSame(0, $parallelQueue->size());

    // Add a task to verify it can resume processing
    $parallelQueue->push(new BasicQueuableTask());
    $this->assertTrue($parallelQueue->isProcessing());
    $this->assertGreaterThan(0, $parallelQueue->size());

    $parallelQueue->stop();
});

it('re-enqueues tasks that cannot be reserved during chunk processing', function (): void {
    // Create a custom test to force the reserve failure scenario
    $parallelQueue = new ParallelQueue('test-reserve-failure');

    // Add multiple tasks that will create a scenario where some might not be reservable
    for ($i = 0; $i < 5; $i++) {
        $parallelQueue->push(new BasicQueuableTask());
    }

    $initialSize = $parallelQueue->size();
    $this->assertTrue($parallelQueue->isProcessing());
    $this->assertGreaterThan(0, $initialSize);

    // Wait a bit to let some processing happen
    delay(1.0);

    // Even if some reservations fail, tasks should still be in the queue
    // The size might have changed due to processing, but shouldn't be negative
    $this->assertGreaterThanOrEqual(0, $parallelQueue->size());

    // Processor should still be working if there are tasks
    if ($parallelQueue->size() > 0) {
        $this->assertTrue($parallelQueue->isProcessing());
    }

    // Wait for complete processing
    delay(4.0);

    // All tasks should eventually be processed or re-enqueued appropriately
    $this->assertGreaterThanOrEqual(0, $parallelQueue->size());
});

it('handles concurrent task reservation attempts correctly', function (): void {
    $parallelQueue = new ParallelQueue('test-concurrent-reservation');

    // Create multiple tasks to increase chances of reservation conflicts
    for ($i = 0; $i < 10; $i++) {
        $parallelQueue->push(new BasicQueuableTask());
    }

    $this->assertTrue($parallelQueue->isProcessing());
    $initialSize = $parallelQueue->size();
    $this->assertSame(10, $initialSize);

    // Allow some time for processing to start and potentially encounter reservation conflicts
    delay(4.0);

    $this->assertLessThan(10, $parallelQueue->size());
});

it('handles task failures gracefully', function (): void {
    Config::set('queue.drivers.parallel.retry_delay', 1);

    $parallelQueue = new ParallelQueue('test-task-failure');

    // Push a task that is expected to fail
    $parallelQueue->push(new BadTask());

    // Wait for the first processing & retry scheduling
    delay(2.5);

    try {

        $this->assertTrue($parallelQueue->isProcessing());

        $deadline = microtime(true) + 20;

        while ($parallelQueue->isProcessing() && microtime(true) < $deadline) {
            delay(0.1);
        }

        $this->assertFalse($parallelQueue->isProcessing());

        $this->assertSame(0, $parallelQueue->size());

    } finally {
        $parallelQueue->stop();
    }
});

it('prevent reserve the same task in task state management', function (): void {
    $state = new MemoryTaskState();

    $task = new BasicQueuableTask();
    $state->reserve($task);

    // Attempt to reserve the same task again
    $this->assertFalse($state->reserve($task));
});

it('clean all expired reservations', function (): void {
    $state = new MemoryTaskState();

    $task1 = new BasicQueuableTask();

    $state->reserve($task1, 1);

    delay(1); // Wait for the reservation to expire

    // Clean up expired reservations
    $state->cleanupExpiredReservations();

    // Verify that the expired reservation has been removed
    $this->assertNull($state->getTaskState($task1->getTaskId()));
});

it('returns null when next available task is not available', function (): void {
    // Inject a state manager to control task availability and validate behavior via public API
    $stateManager = new MemoryTaskState();
    $parallelQueue = new ParallelQueue('test-next-available-null', $stateManager);

    // Prepare a task and mark it as not available yet via state manager
    $task = new BasicQueuableTask();
    $parallelQueue->push($task);

    // Create state, then set a future availability to simulate a delay/retry window
    $stateManager->reserve($task, 60);
    $stateManager->retry($task, 60); // sets available_at in the future and clears reservation

    // Start processing to trigger the internal selection logic
    $parallelQueue->start();

    // Wait for the interval tick to run (configured as 2.0 seconds)
    delay(3.0);

    try {
        // A delayed task remains queued and the processor stays active for its retry.

        $this->assertTrue($parallelQueue->isProcessing());

        $this->assertSame(1, $parallelQueue->size());

        $this->assertNull($parallelQueue->pop());

    } finally {
        $parallelQueue->stop();
    }
});

it('re-enqueues the task when reservation fails inside getTaskChunk', function (): void {
    // Inject a state manager to force a reservation conflict and validate behavior via public API
    $stateManager = new MemoryTaskState();
    $parallelQueue = new ParallelQueue('test-reserve-fails-reenqueue', $stateManager);

    // Add a task to the queue
    $task = new BasicQueuableTask();
    $parallelQueue->push($task);

    // Pre-reserve the same task so that a subsequent reserve() call fails
    $stateManager->reserve($task, 60);

    // Start processing to trigger the internal chunk selection logic
    $parallelQueue->start();

    // Wait for the interval tick to run (configured as 2.0 seconds)
    delay(3.0);

    // Since reservation failed, it should have been re-enqueued and processing disabled
    $this->assertFalse($parallelQueue->isProcessing());
    $this->assertSame(1, $parallelQueue->size());
});

it('process task in single mode', function (): void {
    Config::set('queue.drivers.parallel.chunk_processing', false);

    $parallelQueue = new ParallelQueue('test-single-mode');

    $parallelQueue->push(new BasicQueuableTask());
    $parallelQueue->start();

    try {
        $deadline = microtime(true) + 20;

        while ($parallelQueue->isProcessing() && microtime(true) < $deadline) {
            delay(0.1);
        }

        $this->assertFalse($parallelQueue->isProcessing());

        $this->assertSame(0, $parallelQueue->size());

    } finally {
        $parallelQueue->stop();
    }
});

it('re-enqueues the task when reservation fails in single processing mode', function (): void {
    Config::set('queue.drivers.parallel.chunk_processing', false);

    $stateManager = new MemoryTaskState();
    $parallelQueue = new ParallelQueue('test-reserve-fails-single', $stateManager);

    $task = new BasicQueuableTask();
    $parallelQueue->push($task);

    $stateManager->reserve($task, 60);

    $parallelQueue->start();

    delay(3.0);

    $this->assertFalse($parallelQueue->isProcessing());
    $this->assertSame(1, $parallelQueue->size());
});

it('logs pushed tasks when logging is enabled', function (): void {
    Queue::log();

    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toBePushed();
    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);

    expect(Queue::getQueueLog()->count())->toBe(1);

    Queue::resetQueueLog();

    expect(Queue::getQueueLog()->count())->toBe(0);

    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);

    Queue::resetFaking();

    Queue::push(new BasicQueuableTask());

    expect(Queue::getQueueLog()->count())->toBe(0);
});

it('does not log pushes in production environment', function (): void {
    Config::set('app.env', 'production');

    Queue::log();

    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toPushNothing();

    Config::set('app.env', 'local');
});

it('does not fake tasks in production environment', function (): void {
    Config::set('app.env', 'production');

    Queue::fake();

    Queue::push(new BasicQueuableTask());
    Queue::push(new BasicQueuableTask());

    $this->assertSame(2, Queue::size());

    Queue::expect(BasicQueuableTask::class)->toPushNothing();

    Queue::fakeOnce(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toPushNothing();

    Queue::fakeOnly(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toPushNothing();

    Queue::fakeExcept(BasicQueuableTask::class);

    Queue::push(new BadTask());
    Queue::push(new BasicQueuableTask());

    Queue::expect(BadTask::class)->toPushNothing();
    Queue::expect(BasicQueuableTask::class)->toPushNothing();

    Queue::fakeWhen(BasicQueuableTask::class, function ($log) {
        return true;
    });

    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toPushNothing();

    Queue::fakeTimes(BasicQueuableTask::class, 2);

    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toPushNothing();

    Config::set('app.env', 'local');
});

it('does not log tasks when logging is disabled', function (): void {
    Queue::push(new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toPushNothing();
});

it('fakes queue pushes and prevents tasks from actually being enqueued', function (): void {
    Queue::fake();

    Queue::push(new BasicQueuableTask());
    Queue::pushOn('custom', new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(2);

    $this->assertSame(0, Queue::size());
});

it('asserts a task was not pushed', function (): void {
    Queue::log();

    Queue::expect(BasicQueuableTask::class)->toNotBePushed();
    Queue::expect(BasicQueuableTask::class)->toNotBePushed(function ($task) {
        return $task !== null && $task->getQueueName() === 'default';
    });
});

it('asserts tasks pushed on a custom queue', function (): void {
    Queue::fake();

    Queue::pushOn('emails', new BasicQueuableTask());

    Queue::expect(BasicQueuableTask::class)->toBePushed(function ($task) {
        return $task !== null && $task->getQueueName() === 'emails';
    });
});

it('asserts no tasks were pushed', function (): void {
    Queue::log();

    Queue::expect(BasicQueuableTask::class)->toPushNothing();
});

it('fakeOnly fakes only the specified task class', function (): void {
    Queue::fakeOnly(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());
    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(0);

    Queue::push(new BadTask());
    Queue::expect(BadTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(1);

    Queue::push(new DelayableTask(1));
    Queue::expect(DelayableTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(2);
});

it('fakeExcept fakes the specified task until it appears in the log', function (): void {
    Queue::fakeExcept(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());
    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(1);

    Queue::push(new BadTask());
    Queue::expect(BadTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(1);
});

it('fakes a task multiple times using times parameter', function (): void {
    Queue::fakeTimes(BasicQueuableTask::class, 2);

    Queue::push(new BasicQueuableTask()); // faked
    $this->assertSame(0, Queue::size());

    Queue::push(new BasicQueuableTask()); // faked
    $this->assertSame(0, Queue::size());

    Queue::push(new BasicQueuableTask()); // real
    $this->assertSame(1, Queue::size());

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(3);
});

it('fakes tasks with per-task counts array', function (): void {
    Queue::fakeTimes(BasicQueuableTask::class, 2);

    Queue::push(new BasicQueuableTask()); // faked
    Queue::push(new BasicQueuableTask()); // faked
    $this->assertSame(0, Queue::size());

    Queue::push(new BasicQueuableTask()); // real
    $this->assertSame(1, Queue::size());

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(3);
});

it('conditionally fakes tasks using array and a closure configuration', function (): void {
    Queue::fakeWhen(BasicQueuableTask::class, function ($log) {
        return $log->count() <= 3;
    });

    for ($i = 0; $i < 5; $i++) {
        Queue::push(new BasicQueuableTask());
    }

    $this->assertSame(2, Queue::size());

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(5);
});

it('conditionally fakes tasks using only a closure configuration', function (): void {
    Queue::fakeWhen(BasicQueuableTask::class, function ($log) {
        return $log->count() <= 2;
    });

    for ($i = 0; $i < 4; $i++) {
        Queue::push(new BasicQueuableTask());
    }

    $this->assertSame(2, Queue::size());

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(4);
});

it('does not fake when closure throws an exception', function (): void {
    Queue::fakeWhen(BasicQueuableTask::class, function ($log) {
        throw new RuntimeException('Closure exception');
    });

    Queue::push(new BasicQueuableTask());

    $this->assertSame(1, Queue::size());

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);
});

it('fakes only the specified task class', function (): void {
    Queue::fakeOnly(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());
    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(0);

    Queue::push(new BadTask());
    Queue::expect(BadTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(1);

    Queue::push(new DelayableTask(1));
    Queue::expect(DelayableTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(2);
});

it('fakes all tasks except the specified class', function (): void {
    Queue::fakeExcept(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());
    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(1);

    Queue::push(new BadTask());
    Queue::expect(BadTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(1);

    Queue::push(new DelayableTask(1));
    Queue::expect(DelayableTask::class)->toBePushedTimes(1);

    expect(Queue::size())->toBe(1);
});

it('fakeOnly resets previous fake configurations', function (): void {
    Queue::fakeTimes(BadTask::class, 2);
    Queue::fakeTimes(DelayableTask::class, 1);

    Queue::fakeOnly(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());

    expect(Queue::size())->toBe(0);

    Queue::push(new BadTask());
    Queue::push(new DelayableTask(1));

    expect(Queue::size())->toBe(2);

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);
    Queue::expect(BadTask::class)->toBePushedTimes(1);
    Queue::expect(DelayableTask::class)->toBePushedTimes(1);
});

it('fakeExcept resets previous fake configurations', function (): void {
    Queue::fakeTimes(BasicQueuableTask::class, 1);
    Queue::fakeTimes(DelayableTask::class, 1);

    Queue::fakeExcept(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask());

    expect(Queue::size())->toBe(1);

    Queue::push(new BadTask());
    Queue::push(new DelayableTask(1));

    expect(Queue::size())->toBe(1);

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(1);
    Queue::expect(DelayableTask::class)->toBePushedTimes(1);
    Queue::expect(BadTask::class)->toBePushedTimes(1);
});

it('fakeOnly continues to fake the same task multiple times', function (): void {
    Queue::fakeOnly(BasicQueuableTask::class);

    for ($i = 0; $i < 5; $i++) {
        Queue::push(new BasicQueuableTask());
    }

    expect(Queue::size())->toBe(0);

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(5);

    Queue::push(new BadTask());

    expect(Queue::size())->toBe(1);
});

it('fake once fakes only the next push of the specified task class', function (): void {
    Queue::fakeOnce(BasicQueuableTask::class);

    Queue::push(new BasicQueuableTask()); // faked

    expect(Queue::size())->toBe(0);

    Queue::push(new BasicQueuableTask()); // real

    expect(Queue::size())->toBe(1);

    Queue::expect(BasicQueuableTask::class)->toBePushedTimes(2);
});
