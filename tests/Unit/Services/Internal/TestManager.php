<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Internal;

use Closure;
use Phenix\Services\Manager;
use RuntimeException;
use stdClass;

class TestManager extends Manager
{
    public string $default = 'foo';
    public int $calls = 0;
    public Closure|null $factory = null;

    public function getDefaultDriver(): string
    {
        return $this->default;
    }

    protected function createFooDriver(): object
    {
        if (++$this->calls > 20) {
            throw new RuntimeException('Recursion guard');
        }

        return $this->factory ? ($this->factory)() : new stdClass();
    }

    protected function createBarDriver(): object
    {
        return new stdClass();
    }

    protected function create0Driver(): object
    {
        return new stdClass();
    }

    protected function createAliasDriver(): object
    {
        return $this->driver('foo');
    }

    private function createHiddenDriver(): object
    {
        return new stdClass();
    }

    protected function createBrokenDriver(string $argument): object
    {
        return new stdClass();
    }
}
