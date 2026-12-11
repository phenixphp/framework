<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use Phenix\Providers\ServiceProvider;

class ProviderBootstrapCommandProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands([ProviderBootstrapCommand::class, ProviderBootstrapCommand::class]);
    }
}
