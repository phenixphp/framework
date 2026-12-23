<?php

declare(strict_types=1);

namespace Tests\Unit\Routing\Console;

use Phenix\Facades\Route;
use Phenix\Http\Response;
use Phenix\Routing\Console\RouteList;
use Phenix\Routing\Router;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;
use Tests\Unit\Routing\AcceptJsonResponses;
use Tests\Unit\Routing\Internal\ItemController;
use Tests\Unit\Routing\Internal\RecordingMiddleware;

class RouteListFilterTest extends TestCase
{
    public function testNameFilterKeepsZeroAndExcludesAnonymousRoutes(): void
    {
        Route::get('/unnamed', fn (): Response => response()->plain('Unnamed'));
        Route::get('/zero', fn (): Response => response()->plain('Zero'))->name('0');
        Route::post('/another', fn (): Response => response()->plain('Another'))->name('another');

        $json = $this->phenix('route:list', ['--name' => '0', '--path' => '/zero', '--method' => 'GET', '--json' => true]);

        $json->assertCommandIsSuccessful();
        $routes = json_decode($json->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['/zero'], array_column($routes, 'path'));
        $this->assertSame(['0'], array_column($routes, 'name'));

        $table = $this->phenix('route:list', ['--name' => '0']);
        $table->assertCommandIsSuccessful();

        $this->assertStringContainsString('/zero', $table->getDisplay());
        $this->assertStringNotContainsString('/unnamed', $table->getDisplay());
        $this->assertStringNotContainsString('/another', $table->getDisplay());
    }

    public function testListingIsNonDestructiveAndRequiresNoControllerOrMiddlewareInstance(): void
    {
        $group = Route::middleware(AcceptJsonResponses::class)->group(function (Router $router): void {
            $router->post('users/{id:\d+}', [ItemController::class, 'store'])
                ->middleware(RecordingMiddleware::class);
        });

        $command = new CommandTester(new RouteList());
        $command->execute([]);
        $command->assertCommandIsSuccessful();

        $table = $command->getDisplay();

        $this->assertStringContainsString('Action', $table);
        $this->assertStringContainsString('ItemController@store', $table);
        $this->assertStringNotContainsString('Middleware', $table);
        $this->assertStringNotContainsString('Params', $table);

        $group->prefix('api');

        Route::get('extra', fn () => null);

        $command->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $command->assertCommandIsSuccessful();
        $verbose = $command->getDisplay();

        $this->assertStringContainsString('/api/users', $verbose);
        $this->assertStringContainsString('AcceptJsonResponses, RecordingMiddleware', $verbose);
        $this->assertStringContainsString('Params', $verbose);
        $this->assertStringContainsString('Closure', $verbose);

        $command->execute(['--json' => true, '--name' => 'missing']);
        $this->assertSame('[]', trim($command->getDisplay()));
    }

    public function testCompilerErrorsGoToStderrEvenWhenFiltered(): void
    {
        Route::get('one', fn () => null)->name('same');

        $second = Route::post('two', fn () => null)->name('same');
        $command = new CommandTester(new RouteList());
        $status = $command->execute(['--json' => true, '--method' => 'GET'], ['capture_stderr_separately' => true]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame('', $command->getDisplay());
        $this->assertStringContainsString('GET /one', $command->getErrorOutput());
        $this->assertStringContainsString('POST /two', $command->getErrorOutput());

        $second->name('different');
        $command->execute([]);
        $command->assertCommandIsSuccessful();
    }
}
