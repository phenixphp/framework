<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Internal;

class CustomManager extends TestManager
{
    protected function createDriver(string $driver): object
    {
        return (object) ['name' => $driver];
    }
}
