<?php

declare(strict_types=1);

namespace Phenix\Queue;

use Phenix\Database\Constants\Driver as DatabaseDriver;
use Phenix\Facades\Redis;
use Phenix\Queue\Concerns\CaptureTasks;
use Phenix\Queue\Constants\QueueDriver;
use Phenix\Queue\Contracts\Queue;
use Phenix\Tasks\QueuableTask;

class QueueManager
{
    use CaptureTasks;

    protected array $drivers = [];

    protected QueueConfig $config;

    public function __construct(QueueConfig|null $config = null)
    {
        $this->config = $config ?? new QueueConfig();
    }

    public function push(QueuableTask $task): void
    {
        $this->recordPush($task);

        if ($this->shouldFakeTask($task)) {
            $this->consumeFakedTask($task);

            return;
        }

        $this->driver()->push($task);
    }

    public function pushOn(string $queueName, QueuableTask $task): void
    {
        $task->setQueueName($queueName);
        $this->recordPush($task);

        if ($this->shouldFakeTask($task)) {
            $this->consumeFakedTask($task);

            return;
        }

        $this->driver()->pushOn($queueName, $task);
    }

    public function pop(string|null $queueName = null): QueuableTask|null
    {
        return $this->driver()->pop($queueName);
    }

    public function size(): int
    {
        return $this->driver()->size();
    }

    /**
     * @return array<int, QueuableTask>
     */
    public function popChunk(int $limit, string|null $queueName = null): array
    {
        return $this->driver()->popChunk($limit, $queueName);
    }

    public function clear(): void
    {
        $this->driver()->clear();
    }

    public function getConnectionName(): string
    {
        return $this->driver()->getConnectionName();
    }

    public function setConnectionName(string $name): void
    {
        $this->driver()->setConnectionName($name);
    }

    public function driver(QueueDriver|null $driverName = null): Queue
    {
        $driverName = $this->resolveDriverName($driverName);

        return $this->drivers[$driverName->value] ??= $this->resolveDriver($driverName);
    }

    protected function resolveDriverName(QueueDriver|null $driverName = null): QueueDriver
    {
        return $driverName ?? QueueDriver::from($this->config->default());
    }

    protected function resolveDriver(QueueDriver $driverName): Queue
    {
        return match ($driverName) {
            QueueDriver::PARALLEL => $this->createParallelDriver(),
            QueueDriver::DATABASE => $this->createDatabaseDriver(),
            QueueDriver::REDIS => $this->createRedisDriver(),
        };
    }

    protected function createParallelDriver(): Queue
    {
        return new ParallelQueue();
    }

    protected function createDatabaseDriver(): Queue
    {
        $config = $this->config->getDriver(QueueDriver::DATABASE->value);

        return new DatabaseQueue(
            connection: $config['connection'] ?? DatabaseDriver::MYSQL->value,
            queueName: $config['queue'] ?? 'default',
            table: $config['table'] ?? 'tasks',
            retryAfter: (int) ($config['retry_after'] ?? 90)
        );
    }

    protected function createRedisDriver(): Queue
    {
        $config = $this->config->getDriver(QueueDriver::REDIS->value);

        $client = Redis::connection($this->config->getConnection())->client();

        return new RedisQueue(
            redis: $client,
            queueName: $config['queue'] ?? 'default',
            reservationTimeout: (int) ($config['reservation_timeout'] ?? 60)
        );
    }
}
