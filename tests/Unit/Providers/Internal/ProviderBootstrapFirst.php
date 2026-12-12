<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Internal;

use Phenix\Providers\ServiceProvider;
use stdClass;

class ProviderBootstrapFirst extends ServiceProvider
{
    public static array $events = [];

    public function boot(): void
    {
        self::$events[] = 'first';
    }

    public function provides(string $id): bool
    {
        return $id === 'bootstrap-service';
    }

    public function register(): void
    {
        self::$events[] = 'register';
        $this->bind('bootstrap-service', new stdClass());
    }
}
