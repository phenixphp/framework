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
        self::$commands[] = $command;
    }

    public static function pushCommands(array $commands): void
    {
        foreach ($commands as $command) {
            self::pushCommand($command);
        }
    }

    public function registerCommands(): void
    {
        foreach (array_unique([...self::$commands, ...($this->registry?->all() ?? [])]) as $command) {
            $this->addCommand(new $command());
        }
    }
}
