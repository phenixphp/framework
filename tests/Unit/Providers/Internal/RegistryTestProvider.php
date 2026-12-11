<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use Phenix\Providers\ServiceProvider;

class RegistryTestProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands(RegistryTestCommand::class);
    }
}
