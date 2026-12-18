<?php

declare(strict_types=1);

namespace Phenix\Services;

use Amp\DeferredFuture;
use Fiber;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use Throwable;

abstract class Manager
{
    protected array $drivers;

    /** @var array<string, array{owner: Fiber|null, ready: DeferredFuture<void>}> */
    private array $pending = [];

    public function __construct()
    {
        $this->drivers = [];
    }

    abstract public function getDefaultDriver(): string;

    public function driver(string|null $driver = null): object
    {
        $driver ??= $this->getDefaultDriver();

        if (trim($driver) === '') {
            throw $this->invalidDriver($driver);
        }

        if (isset($this->drivers[$driver])) {
            return $this->drivers[$driver];
        }

        $owner = Fiber::getCurrent();

        if (isset($this->pending[$driver])) {
            $pending = $this->pending[$driver];

            if ($pending['owner'] === $owner) {
                throw new LogicException("Circular dependency while resolving driver [{$driver}].");
            }

            $pending['ready']->getFuture()->await();

            return $this->drivers[$driver];
        }

        $ready = new DeferredFuture();
        $this->pending[$driver] = ['owner' => $owner, 'ready' => $ready];

        try {
            $this->drivers[$driver] = $this->createDriver($driver);
            $ready->complete();

            return $this->drivers[$driver];
        } catch (Throwable $exception) {
            // The creator rethrows the error even when no other fiber is waiting.
            $ready->getFuture()->ignore();
            $ready->error($exception);

            throw $exception;
        } finally {
            unset($this->pending[$driver]);
        }
    }

    protected function createDriver(string $driver): object
    {
        $method = 'create' . ucfirst($driver) . 'Driver';

        if (! method_exists($this, $method)) {
            throw $this->invalidDriver($driver);
        }

        $factory = new ReflectionMethod($this, $method);

        if ($factory->isPrivate()) {
            throw $this->invalidDriver($driver);
        }

        if ($factory->getNumberOfRequiredParameters() > 0) {
            $manager = static::class;

            throw new LogicException("Factory {$manager}::{$method} for driver [{$driver}] must accept zero arguments.");
        }

        return $this->{$method}();
    }

    private function invalidDriver(string $driver): InvalidArgumentException
    {
        $manager = static::class;

        return new InvalidArgumentException("Unsupported driver [{$driver}] for {$manager}.");
    }
}
