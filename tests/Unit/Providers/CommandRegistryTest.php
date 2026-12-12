<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use League\Container\Container;
use Phenix\Console\CommandRegistry;
use Phenix\Console\Phenix;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Unit\Providers\Internal\CompetingCommand;
use Tests\Unit\Providers\Internal\RegistryTestProvider;

class CommandRegistryTest extends TestCase
{
    public function testAcceptsKeyedAndEmptyCommandLists(): void
    {
        $registry = new CommandRegistry();
        $registry->add([]);
        $registry->add(['named' => 'First', 2 => 'Second']);

        self::assertSame(['First', 'Second'], $registry->all());
    }

    public function testDuplicateClassAcrossRegistriesIsInstantiatedOnce(): void
    {
        $property = new ReflectionProperty(Phenix::class, 'commands');
        $original = $property->getValue();
        CompetingCommand::$instances = 0;

        try {
            Phenix::pushCommand(CompetingCommand::class);

            $registry = new CommandRegistry();
            $registry->add([CompetingCommand::class]);
            $console = new Phenix($registry);
            $console->registerCommands();

            self::assertSame(1, CompetingCommand::$instances);
        } finally {
            $property->setValue(null, $original);
        }
    }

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
