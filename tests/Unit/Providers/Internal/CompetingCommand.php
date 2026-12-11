<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use Symfony\Component\Console\Command\Command;

class CompetingCommand extends Command
{
    public static int $instances = 0;

    protected function configure(): void
    {
        self::$instances++;
        $this->setName('bootstrap-command');
    }
}
