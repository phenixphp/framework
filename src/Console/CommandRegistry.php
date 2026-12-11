<?php

declare(strict_types=1);

namespace Phenix\Console;

class CommandRegistry
{
    private static int $sequence = 0;

    private array $commands = [];

    public function add(array $commands): void
    {
        foreach ($commands as $command) {
            $this->commands[self::nextSequence()] = $command;
        }
    }

    public function all(): array
    {
        return array_values($this->commands);
    }

    public function entries(): array
    {
        return $this->commands;
    }

    public static function nextSequence(): int
    {
        return self::$sequence++;
    }
}
