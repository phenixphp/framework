<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use Phenix\Providers\ServiceProvider;

class ProviderBootstrapNeedsArgument extends ServiceProvider
{
    public function __construct(string $required)
    {
    }
}
