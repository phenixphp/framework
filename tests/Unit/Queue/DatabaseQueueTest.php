<?php

declare(strict_types=1);

use Amp\Sql\SqlTransaction;
use Phenix\Database\Constants\Connection;
use Phenix\Database\TransactionManager;
use Phenix\Facades\Config;
use Phenix\Facades\DB;
use Phenix\Facades\Queue;
use Phenix\Queue\Constants\QueueDriver;
use Phenix\Queue\DatabaseQueue;
use Phenix\Queue\QueueManager;
use Phenix\Queue\StateManagers\DatabaseTaskState;
use Phenix\Util\Arr;
use Tests\Mocks\Database\MysqlConnectionPool;
use Tests\Mocks\Database\Result;
use Tests\Mocks\Database\Statement;
use Tests\Unit\Tasks\Internal\BasicQueuableTask;

beforeEach(function (): void {
    Config::set('queue.default', QueueDriver::DATABASE->value);
    Config::set('queue.drivers.database.connection', 'default'); // Set fake connection
});

it('pushes a task onto the queue', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->with($this->callback(function (array $params): bool {
            return Arr::get($params, 5) === 'default';
        }))
        ->willReturn(new Result([['Query OK']]));

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $this->app->swap(Connection::default(), $connection);

    BasicQueuableTask::dispatch();
});

it('pushes a task onto the queue with custom queue name', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->with($this->callback(function (array $params): bool {
            return Arr::get($params, 5) === 'custom-queue';
        }))
        ->willReturn(new Result([['Query OK']]));

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $this->app->swap(Connection::default(), $connection);

    BasicQueuableTask::enqueue()
        ->onQueue('custom-queue')
        ->dispatch();
});

it('pushes a task onto the queue with custom connection', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->with($this->callback(function (array $params): bool {
            return Arr::get($params, 5) === 'default';
        }))
        ->willReturn(new Result([['Query OK']]));

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $this->app->swap(Connection::default(), $connection);

    BasicQueuableTask::enqueue()
        ->onConnection('default')
        ->dispatch();
});

it('enqueues the task', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->with($this->callback(function (array $params): bool {
            return Arr::get($params, 5) === 'default';
        }))
        ->willReturn(new Result([['Query OK']]));

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $this->app->swap(Connection::default(), $connection);

    Queue::push(new BasicQueuableTask());
});

it('enqueues the task on a custom queue', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->with($this->callback(function (array $params): bool {
            return Arr::get($params, 5) === 'custom-queue';
        }))
        ->willReturn(new Result([['Query OK']]));

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $this->app->swap(Connection::default(), $connection);

    Queue::pushOn('custom-queue', new BasicQueuableTask());
});

it('returns a task', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();
    $transaction = $this->getMockBuilder(SqlTransaction::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queuableTask = new BasicQueuableTask();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->willReturn(new Result([
            [
                'id' => $queuableTask->getTaskId(),
                'payload' => $queuableTask->getPayload(),
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => (new DateTime())->format('Y-m-d H:i:s'),
                'created_at' => (new DateTime())->format('Y-m-d H:i:s'),
            ],
        ]));

    $transaction->expects($this->exactly(2))
        ->method('prepare')
        ->willReturnOnConsecutiveCalls(
            $databaseStatement,
            new Statement(new Result([['Query OK']])),
        );

    $connection->expects($this->once())
        ->method('beginTransaction')
        ->willReturn($transaction);

    $this->app->swap(Connection::default(), $connection);

    $task = Queue::pop();

    expect($task)->not->toBeNull();
});

it('rejects unauthorized serialized payloads', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();
    $transaction = $this->getMockBuilder(SqlTransaction::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->willReturn(new Result([
            [
                'id' => 'unauthorized-task',
                'payload' => serialize(new stdClass()),
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => (new DateTime())->format('Y-m-d H:i:s'),
                'created_at' => (new DateTime())->format('Y-m-d H:i:s'),
            ],
        ]));

    $transaction->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $connection->expects($this->once())
        ->method('beginTransaction')
        ->willReturn($transaction);

    $this->app->swap(Connection::default(), $connection);

    expect(Queue::pop())->toBeNull();
});

it('returns null when no queued task exists', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();
    $transaction = $this->getMockBuilder(SqlTransaction::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->willReturn(new Result([[]]));

    $transaction->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $connection->expects($this->once())
        ->method('beginTransaction')
        ->willReturn($transaction);

    $this->app->swap(Connection::default(), $connection);

    $task = Queue::pop();

    expect($task)->toBeNull();
});

it('returns null when reservation fails (state manager returns false)', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();
    $transaction = $this->getMockBuilder(SqlTransaction::class)->getMock();

    $selectStmt = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $queued = new BasicQueuableTask();

    $selectStmt->expects($this->once())
        ->method('execute')
        ->willReturn(new Result([
            [
                'id' => $queued->getTaskId(),
                'payload' => $queued->getPayload(),
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => (new DateTime())->format('Y-m-d H:i:s'),
                'created_at' => (new DateTime())->format('Y-m-d H:i:s'),
            ],
        ]));

    $transaction->expects($this->once())
        ->method('prepare')
        ->willReturn($selectStmt);

    $connection->expects($this->once())
        ->method('beginTransaction')
        ->willReturn($transaction);

    $this->app->swap(Connection::default(), $connection);

    $stateManager = $this->getMockBuilder(DatabaseTaskState::class)
        ->disableOriginalConstructor()
        ->getMock();

    $stateManager->expects($this->once())
        ->method('setTransactionManager')
        ->with($this->isInstanceOf(TransactionManager::class));

    $stateManager->expects($this->once())
        ->method('reserve')
        ->with($this->isInstanceOf(BasicQueuableTask::class), 137)
        ->willReturn(false);

    $queue = new DatabaseQueue(
        connection: 'default',
        queueName: 'default',
        table: 'tasks',
        stateManager: $stateManager,
        retryAfter: 137
    );

    $task = $queue->pop();

    expect($task)->toBeNull();
});

it('passes the configured retry interval to the database driver', function (): void {
    Config::set('queue.drivers.database.retry_after', 137);
    $queue = (new QueueManager())->driver();
    $retryAfter = new ReflectionProperty(DatabaseQueue::class, 'retryAfter');

    expect($retryAfter->getValue($queue))->toBe(137);
});


it('returns the queue size', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->with($this->isType('array'))
        ->willReturn(new Result([[ 'count' => 42 ]]));

    $connection->expects($this->once())
        ->method('prepare')
        ->with($this->isType('string'))
        ->willReturn($databaseStatement);

    $this->app->swap(Connection::default(), $connection);

    expect(Queue::size())->toBe(42);
});

it('clears the queue', function (): void {
    $managerMock = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $managerMock->expects($this->once())
        ->method('clear');

    $this->app->swap(QueueManager::class, $managerMock);

    Queue::clear();
});

it('gets and sets the connection name via Queue facade', function (): void {
    $managerMock = $this->getMockBuilder(QueueManager::class)
        ->disableOriginalConstructor()
        ->getMock();

    $managerMock->expects($this->once())
        ->method('getConnectionName')
        ->willReturn('custom-connection');

    $managerMock->expects($this->once())
        ->method('setConnectionName')
        ->with('custom-connection');

    $this->app->swap(QueueManager::class, $managerMock);

    expect(Queue::getConnectionName())->toBe('custom-connection');

    Queue::setConnectionName('custom-connection');
});

it('clears the database queue', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $databaseStatement = $this->getMockBuilder(Statement::class)
        ->disableOriginalConstructor()
        ->getMock();

    $databaseStatement->expects($this->once())
        ->method('execute')
        ->willReturn(new Result([]));

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn($databaseStatement);

    $this->app->swap(Connection::default(), $connection);

    Queue::clear();
});

it('cleans expired reservations in database task state', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn(new Statement(new Result([["Query OK"]])));

    $this->app->swap(Connection::default(), $connection);

    $state = new DatabaseTaskState();

    $state->cleanupExpiredReservations();
});

it('does not apply an old attempt to a newer sqlite reservation', function (): void {
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phenix-reservation-' . bin2hex(random_bytes(8)) . '.sqlite';
    touch($path);

    Config::set('database.connections.sqlite.database', $path);

    $db = DB::connection('sqlite');
    $db->unprepared('CREATE TABLE tasks (id TEXT PRIMARY KEY, attempts INTEGER, reserved_at TEXT, available_at TEXT, failed_at TEXT, exception TEXT)');
    $task = new BasicQueuableTask();
    $old = clone $task;
    $old->setAttempts(1);
    $task->setAttempts(2);

    try {
        $db->table('tasks')->insert([
            'id' => $task->getTaskId(),
            'attempts' => 2,
            'reserved_at' => '2000-01-01 00:00:00',
        ]);

        $state = new DatabaseTaskState('sqlite');
        $state->retry($task, 0);
        $row = $state->getTaskState($task->getTaskId());

        expect($row['reserved_at'])->toBeNull();

        $state->complete($task);
        $state->fail($task, new RuntimeException('released failure'));
        $row = $state->getTaskState($task->getTaskId());

        expect($row['failed_at'])->toBeNull();

        $db->table('tasks')->whereEqual('id', $task->getTaskId())->update(['reserved_at' => '2000-01-01 00:00:00']);
        $state->fail($task, new RuntimeException('expired failure'));
        $row = $state->getTaskState($task->getTaskId());

        expect($row['exception'])->toContain('expired failure');

        $db->table('tasks')->whereEqual('id', $task->getTaskId())->update([
            'reserved_at' => '2000-01-01 00:00:00',
            'failed_at' => null,
        ]);
        $state->complete($task);

        expect($state->getTaskState($task->getTaskId()))->toBeNull();

        DB::connection('sqlite')->table('tasks')->insert([
            'id' => $task->getTaskId(),
            'attempts' => 2,
            'reserved_at' => '2099-01-01 00:00:00',
        ]);

        $state->complete($old);
        $state->retry($old, 0);
        $state->fail($old, new RuntimeException('stale failure'));
        $row = $state->getTaskState($task->getTaskId());

        expect($row['attempts'])->toBe(2);
        expect($row['reserved_at'])->toBe('2099-01-01 00:00:00');
        expect($row['failed_at'])->toBeNull();

        $state->retry($task, 0);
        $row = $state->getTaskState($task->getTaskId());

        expect($row['reserved_at'])->toBeNull();

        $db->table('tasks')->whereEqual('id', $task->getTaskId())->update(['reserved_at' => '2099-01-01 00:00:00']);
        $state->fail($task, new RuntimeException('current failure'));
        $row = $state->getTaskState($task->getTaskId());

        expect($row['failed_at'])->not->toBeNull();
        expect($row['exception'])->toContain('current failure');

        $db->table('tasks')->whereEqual('id', $task->getTaskId())->update([
            'reserved_at' => '2099-01-01 00:00:00',
            'failed_at' => null,
        ]);
        $state->complete($task);

        expect($state->getTaskState($task->getTaskId()))->toBeNull();
    } finally {
        @unlink($path);
    }
});

it('returns null from getTaskState when task not found', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn(new Statement(new Result([])));

    $this->app->swap(Connection::default(), $connection);

    $state = new DatabaseTaskState();
    $this->assertNull($state->getTaskState('missing-id'));
});

it('returns task state array from getTaskState when found', function (): void {
    $connection = $this->getMockBuilder(MysqlConnectionPool::class)->getMock();

    $row = [
        'id' => 'task-123',
        'queue_name' => 'default',
        'payload' => serialize(new BasicQueuableTask()),
        'attempts' => 1,
        'reserved_at' => null,
        'available_at' => (new DateTime())->format('Y-m-d H:i:s'),
        'created_at' => (new DateTime())->format('Y-m-d H:i:s'),
    ];

    $connection->expects($this->once())
        ->method('prepare')
        ->willReturn(new Statement(new Result([$row])));

    $this->app->swap(Connection::default(), $connection);

    $state = new DatabaseTaskState();
    $data = $state->getTaskState('task-123');
    $this->assertIsArray($data);
    $this->assertSame('task-123', $data['id']);
    $this->assertSame('default', $data['queue_name']);
    $this->assertArrayHasKey('payload', $data);
});

it('returns a chunk of tasks up to the limit', function (): void {
    $task1 = new BasicQueuableTask();
    $task2 = new BasicQueuableTask();

    $queue = $this->getMockBuilder(DatabaseQueue::class)
        ->setConstructorArgs(['default', 'default', 'tasks', new DatabaseTaskState('default', 'tasks')])
        ->onlyMethods(['pop'])
        ->getMock();

    $queue->expects($this->exactly(3))
        ->method('pop')
        ->with(null)
        ->willReturnOnConsecutiveCalls($task1, $task2, null);

    $chunk = $queue->popChunk(5);

    expect($chunk)->toBeArray();
    expect($chunk)->toHaveCount(2);
    expect($chunk[0])->toBe($task1);
    expect($chunk[1])->toBe($task2);
});

it('returns empty chunk when limit is zero (no pop calls)', function (): void {
    $queue = $this->getMockBuilder(DatabaseQueue::class)
        ->setConstructorArgs(['default', 'default', 'tasks', new DatabaseTaskState('default', 'tasks')])
        ->onlyMethods(['pop'])
        ->getMock();

    $queue->expects($this->never())->method('pop');

    $chunk = $queue->popChunk(0);

    expect($chunk)->toBeArray()->toBeEmpty();
});

it('returns empty chunk when first pop returns null', function (): void {
    $queue = $this->getMockBuilder(DatabaseQueue::class)
        ->setConstructorArgs(['default', 'default', 'tasks', new DatabaseTaskState('default', 'tasks')])
        ->onlyMethods(['pop'])
        ->getMock();

    $queue->expects($this->once())
        ->method('pop')
        ->with(null)
        ->willReturn(null);

    $chunk = $queue->popChunk(3);

    expect($chunk)->toBeArray()->toBeEmpty();
});
