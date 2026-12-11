<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use Symfony\Component\Console\Command\Command;

class ProviderBootstrapGlobalCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('bootstrap-global');
    }
}
