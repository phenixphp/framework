<?php

declare(strict_types=1);

namespace Phenix\Cache\Contracts;

interface AtomicCounter
{
    public function getCounter(string $key): int;

    public function incrementCounter(string $key, int $ttl): int;

    public function resetCounter(string $key): void;
}
