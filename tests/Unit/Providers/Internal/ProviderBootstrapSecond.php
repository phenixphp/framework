<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use Phenix\Providers\ServiceProvider;

class ProviderBootstrapSecond extends ServiceProvider
{
    public function boot(): void
    {
        ProviderBootstrapFirst::$events[] = 'second';
    }
}
