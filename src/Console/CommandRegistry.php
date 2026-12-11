<?php

declare(strict_types=1);

namespace Phenix\Console;

class CommandRegistry
{
    private array $commands = [];

    public function add(array $commands): void
    {
        array_push($this->commands, ...$commands);
    }

    public function all(): array
    {
        return $this->commands;
    }
}
