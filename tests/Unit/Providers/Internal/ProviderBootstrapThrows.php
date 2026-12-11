<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use LogicException;
use Phenix\Providers\ServiceProvider;

class ProviderBootstrapThrows extends ServiceProvider
{
    public function __construct()
    {
        throw new LogicException('constructor failure');
    }
}
