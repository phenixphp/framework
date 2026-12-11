<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use League\Container\Container;
use Phenix\Console\CommandRegistry;
use Phenix\Console\Phenix;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Providers\Internal\RegistryTestProvider;

class CommandRegistryTest extends TestCase
{
    public function testProviderCommandsAreIsolatedBetweenContainers(): void
    {
        $first = new Container();
        $first->add(CommandRegistry::class)->setShared(true);
        $first->addServiceProvider(new RegistryTestProvider());
        $second = new Container();
        $second->add(CommandRegistry::class)->setShared(true);

        $console = new Phenix($first->get(CommandRegistry::class));
        $console->registerCommands();
        $other = new Phenix($second->get(CommandRegistry::class));
        $other->registerCommands();

        self::assertTrue($console->has('registry-test'));
        self::assertFalse($other->has('registry-test'));
    }
}
