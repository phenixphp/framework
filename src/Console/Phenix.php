<?php

declare(strict_types=1);

namespace Phenix\Console;

use Symfony\Component\Console\Application;

class Phenix extends Application
{
    private static array $commands = [];

    public function __construct(private CommandRegistry|null $registry = null)
    {
        parent::__construct('Phenix', '0.0.1');
    }

    public static function pushCommand(string $command): void
    {
        self::$commands[CommandRegistry::nextSequence()] = $command;
    }

    public static function pushCommands(array $commands): void
    {
        foreach ($commands as $command) {
            self::pushCommand($command);
        }
    }

    public function registerCommands(): void
    {
        $commands = self::$commands + ($this->registry?->entries() ?? []);
        ksort($commands);

        foreach (array_unique($commands) as $command) {
            $this->add(new $command());
        }
    }
}
