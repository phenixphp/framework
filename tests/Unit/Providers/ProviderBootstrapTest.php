<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use FilesystemIterator;
use LogicException;
use Phenix\App;
use Phenix\Console\Phenix;
use Phenix\Exceptions\RuntimeException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Tests\Unit\Providers\Internal\CompetingCommand;
use Tests\Unit\Providers\Internal\ProviderBootstrapAbstract;
use Tests\Unit\Providers\Internal\ProviderBootstrapApp;
use Tests\Unit\Providers\Internal\ProviderBootstrapCommand;
use Tests\Unit\Providers\Internal\ProviderBootstrapCommandProvider;
use Tests\Unit\Providers\Internal\ProviderBootstrapFirst;
use Tests\Unit\Providers\Internal\ProviderBootstrapGlobalCommand;
use Tests\Unit\Providers\Internal\ProviderBootstrapNeedsArgument;
use Tests\Unit\Providers\Internal\ProviderBootstrapSecond;
use Tests\Unit\Providers\Internal\ProviderBootstrapThrows;

class ProviderBootstrapTest extends TestCase
{
    private string $path;

    private ReflectionProperty $commandsProperty;

    private array $originalCommands;

    protected function setUp(): void
    {
        parent::setUp();

        $temporaryDirectory = sys_get_temp_dir();
        $separator = DIRECTORY_SEPARATOR;
        $id = bin2hex(random_bytes(8));
        $this->path = "{$temporaryDirectory}{$separator}phenix-providers-{$id}";
        mkdir("{$this->path}{$separator}config", 0755, true);
        mkdir("{$this->path}{$separator}vendor{$separator}composer", 0755, true);
        ProviderBootstrapFirst::$events = [];
        $this->commandsProperty = new ReflectionProperty(Phenix::class, 'commands');
        $this->originalCommands = $this->commandsProperty->getValue();
    }

    protected function tearDown(): void
    {
        $this->commandsProperty->setValue(null, $this->originalCommands);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->path);
        parent::tearDown();
    }

    /** @dataProvider invalidProviders */
    public function testValidatesAllProvidersBeforeBootingAnyProvider(mixed $invalid): void
    {
        $this->configureProviders([ProviderBootstrapFirst::class, $invalid]);

        try {
            (new ProviderBootstrapApp($this->path))->setup();
            self::fail('Expected an invalid provider exception.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('app.providers[1]', $exception->getMessage());
            self::assertSame([], ProviderBootstrapFirst::$events);
        }
    }

    public static function invalidProviders(): array
    {
        return [[123], [[]], [ProviderBootstrapAbstract::class], [ProviderBootstrapNeedsArgument::class]];
    }

    public function testRejectsNonIterableProviderConfiguration(): void
    {
        $this->configureProviders(42);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('app.providers must be iterable');

        (new ProviderBootstrapApp($this->path))->setup();
    }

    public function testBootsProvidersInOrderAndRegistersServicesLazily(): void
    {
        $this->configureProviders([ProviderBootstrapFirst::class, strtolower(ProviderBootstrapFirst::class)], [
            ['name' => 'example/package', 'extra' => ['phenix' => ['providers' => [ProviderBootstrapFirst::class, ProviderBootstrapSecond::class]]]],
        ]);
        (new ProviderBootstrapApp($this->path))->setup();

        self::assertSame(['first', 'second'], ProviderBootstrapFirst::$events);
        App::make('bootstrap-service');
        App::make('bootstrap-service');
        self::assertSame(['first', 'second', 'register'], ProviderBootstrapFirst::$events);
    }

    public function testIsolatesCommandsAcrossApplicationsAndRetainsGlobalCommands(): void
    {
        Phenix::pushCommand(ProviderBootstrapGlobalCommand::class);
        $this->configureProviders([ProviderBootstrapCommandProvider::class]);
        (new ProviderBootstrapApp($this->path))->setup();
        $first = App::make(Phenix::class);

        self::assertTrue($first->has('bootstrap-command'));
        self::assertTrue($first->has('bootstrap-global'));

        $this->configureProviders([]);
        (new ProviderBootstrapApp($this->path))->setup();
        $second = App::make(Phenix::class);

        self::assertFalse($second->has('bootstrap-command'));
        self::assertTrue($second->has('bootstrap-global'));
    }

    public function testPreservesExceptionsRaisedByProviderConstructors(): void
    {
        $this->configureProviders([ProviderBootstrapThrows::class]);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('constructor failure');

        (new ProviderBootstrapApp($this->path))->setup();
    }

    public function testCommandPrecedenceFollowsRegistrationOrder(): void
    {
        $this->configureProviders([ProviderBootstrapCommandProvider::class]);
        (new ProviderBootstrapApp($this->path))->setup();
        Phenix::pushCommand(CompetingCommand::class);
        $console = App::make(Phenix::class);

        self::assertInstanceOf(CompetingCommand::class, $console->find('bootstrap-command'));
    }

    public function testProviderCommandOverridesEarlierGlobalCommand(): void
    {
        Phenix::pushCommand(CompetingCommand::class);
        $this->configureProviders([ProviderBootstrapCommandProvider::class]);
        (new ProviderBootstrapApp($this->path))->setup();
        $console = App::make(Phenix::class);

        self::assertInstanceOf(ProviderBootstrapCommand::class, $console->find('bootstrap-command'));
    }

    public function testRetainedContainerResolvesItsOwnCommandRegistry(): void
    {
        $this->configureProviders([ProviderBootstrapCommandProvider::class]);
        (new ProviderBootstrapApp($this->path))->setup();

        $property = new ReflectionProperty(App::class, 'container');
        $first = $property->getValue();

        $this->configureProviders([]);

        (new ProviderBootstrapApp($this->path))->setup();

        $console = $first->get(Phenix::class);

        self::assertTrue($console->has('bootstrap-command'));
        self::assertFalse(App::make(Phenix::class)->has('bootstrap-command'));
    }

    private function configureProviders(mixed $providers, array $packages = []): void
    {
        $separator = DIRECTORY_SEPARATOR;
        $configuration = var_export(['providers' => $providers], true);
        file_put_contents("{$this->path}{$separator}config{$separator}app.php", "<?php return {$configuration};");
        file_put_contents("{$this->path}{$separator}vendor{$separator}composer{$separator}installed.json", json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
    }
}
