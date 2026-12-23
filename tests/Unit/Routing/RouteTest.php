<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use Amp\Http\Server\RequestHandler;
use InvalidArgumentException;
use LogicException;
use Phenix\App;
use Phenix\Facades\Route;
use Phenix\Http\Constants\HttpMethod;
use Phenix\Http\Request;
use Phenix\Routing\Exceptions\RouteNotFoundException;
use Phenix\Routing\Router;
use Tests\TestCase;
use Tests\Util\AssertRoute;

class RouteTest extends TestCase
{
    /** @dataProvider httpMethods */
    public function testRegistersSupportedHttpMethods(string $method, HttpMethod $httpMethod): void
    {
        $router = new Router();

        $router->{$method}('/', fn () => 'Hello')
            ->name('awesome')
            ->middleware([
                AcceptJsonResponses::class,
            ]);

        AssertRoute::from($router)
            ->methodIs($httpMethod)
            ->nameIs('awesome')
            ->hasMiddlewares([AcceptJsonResponses::class]);
    }

    public function testAddsGetRoutesWithParamsSuccessfully(): void
    {
        $router = new Router();

        $router->get('/users/{user}', fn () => 'Hello')
            ->name('users.show');

        AssertRoute::from($router)
            ->methodIs(HttpMethod::GET)
            ->nameIs('users.show')
            ->containsParameters(['user']);
    }

    public function testAddsGetRoutesWithManyParamsSuccessfully(): void
    {
        $router = new Router();

        $router->get('/users/{user}/posts/{post}', fn () => 'Hello')
            ->name('users.posts.show');

        AssertRoute::from($router)
            ->methodIs(HttpMethod::GET)
            ->nameIs('users.posts.show')
            ->containsParameters(['user', 'post']);
    }

    public function testCanCallAClassCallableMethod(): void
    {
        $this->app->register(WelcomeController::class);

        $router = new Router();

        $router->get('/users/{user}/posts/{post}', [WelcomeController::class, 'index'])
            ->name('users.posts.show');

        AssertRoute::from($router)
            ->methodIs(HttpMethod::GET)
            ->nameIs('users.posts.show')
            ->containsParameters(['user', 'post']);
    }

    public function testCanAddNestedRouteGroups(): void
    {
        $router = new Router();

        $router->middleware(AcceptJsonResponses::class)
            ->name('admin')
            ->prefix('admin')
            ->group(function (Router $route) {
                $route->get('users', fn () => 'User index')
                    ->name('users.index');

                $route->get('users/{user}', fn () => 'User details')
                    ->name('users.show');

                $route->name('accounting')
                    ->prefix('accounting')
                    ->group(function (Router $route) {
                        $route->get('invoices', fn () => 'Invoice index')
                            ->name('invoices.index');

                        $route->prefix('payments')
                            ->name('payments')
                            ->group(function (Router $route) {
                                $route->get('pending', fn () => 'Invoice index')
                                    ->name('pending.index');
                            });
                    });
            });

        $router->get('products', fn () => 'Product index')
            ->name('products.index')
            ->middleware(AcceptJsonResponses::class);

        $expected = [
            [
                'method' => HttpMethod::GET,
                'path' => '/admin/users',
                'middlewares' => [AcceptJsonResponses::class],
                'name' => 'admin.users.index',
            ],
            [
                'method' => HttpMethod::GET,
                'path' => '/admin/users/{user}',
                'middlewares' => [AcceptJsonResponses::class],
                'name' => 'admin.users.show',
            ],
            [
                'method' => HttpMethod::GET,
                'path' => '/admin/accounting/invoices',
                'middlewares' => [AcceptJsonResponses::class],
                'name' => 'admin.accounting.invoices.index',
            ],
            [
                'method' => HttpMethod::GET,
                'path' => '/admin/accounting/payments/pending',
                'middlewares' => [AcceptJsonResponses::class],
                'name' => 'admin.accounting.payments.pending.index',
            ],
            [
                'method' => HttpMethod::GET,
                'path' => '/products',
                'middlewares' => [AcceptJsonResponses::class],
                'name' => 'products.index',
            ],
        ];

        $routes = $router->toArray();

        foreach ($expected as $index => $route) {
            AssertRoute::from($routes[$index])
                ->methodIs($route['method'])
                ->pathIs($route['path'])
                ->hasMiddlewares($route['middlewares'])
                ->nameIs($route['name']);
        }
    }

    public function testCanCreateRouteGroupFromGroupMethod(): void
    {
        $router = new Router();

        $router->group(function (Router $route) {
            $route->get('users', fn () => 'User index')
                ->name('users.index');
        })
        ->middleware(AcceptJsonResponses::class)
        ->name('admin')
        ->prefix('admin');

        AssertRoute::from($router)
            ->methodIs(HttpMethod::GET)
            ->nameIs('admin.users.index')
            ->pathIs('/admin/users');
    }

    public function testNestedGroupsInheritTheirPrefixAndName(): void
    {
        $router = new Router();
        $router->prefix('/api/')->name('api')->group(function (Router $router): void {
            $router->name('v1')->group(function (Router $router): void {
                $router->group(function (Router $router): void {
                    $router->get('/items/', fn (): null => null)->name('index');
                });
            });
        });

        $route = $router->toArray()[0];

        $this->assertSame('/api/items', $route[1]);
        $this->assertSame('api.v1.index', $route[4]);
    }

    public function testRootRoutesWithAndWithoutPrefix(): void
    {
        $router = new Router();
        $router->get('/', fn (): null => null);
        $router->prefix('//api//')->group(function (Router $router): void {
            $router->get('/', fn (): null => null);
        });

        $this->assertSame(['/', '/api'], array_column($router->toArray(), 1));
    }

    public function testLookupsReuseGroupsAndObserveBuilderChanges(): void
    {
        $router = new Router();
        $calls = 0;
        $route = null;
        $router->group(function (Router $router) use (&$calls, &$route): void {
            ++$calls;
            $route = $router->get('/items', fn (): null => null)->name('items');
        });

        $this->assertSame(1, $calls);
        $this->assertSame('/items', $router->pathForName('items'));
        $snapshot = $router->snapshot();
        $route->name('renamed');
        $this->assertSame('items', $snapshot->routes[0]->name);
        $this->assertSame('/items', $router->pathForName('renamed'));
        $this->assertSame(1, $calls);
        $this->expectException(RouteNotFoundException::class);
        $router->pathForName('items');
    }

    public function test_empty_local_name_keeps_the_group_name(): void
    {
        $router = new Router();
        $router->name('admin')->group(function (Router $group): void {
            $group->get('/dashboard', fn (): null => null)->name('');
            $group->get('/settings', fn (): null => null);
            $group->get('/zero', fn (): null => null)->name('0');
        });

        $this->assertSame(['admin', '', 'admin.0'], array_column($router->toArray(), 4));
        $this->assertSame('/dashboard', $router->pathForName('admin'));
        $this->assertSame('/zero', $router->pathForName('admin.0'));
    }

    public function test_dispatch_routes_preserve_changes_after_an_early_lookup(): void
    {
        $router = new Router();
        $calls = 0;
        $child = null;
        $router->group(function (Router $group) use (&$calls, &$child): void {
            ++$calls;
            $child = $group->get('/items', fn (): null => null)->name('early');
        });

        $this->assertSame('/items', $router->pathForName('early'));
        $child->name('ready')->middleware(AcceptJsonResponses::class);

        $routes = $router->toArray();
        $this->assertSame('ready', $routes[0][4]);
        $this->assertInstanceOf(AcceptJsonResponses::class, $routes[0][3][0]);
        $this->assertSame('/items', $router->pathForName('ready'));
        $this->assertSame(1, $calls);
    }

    public function testFacadeAndRouterShareNestedGroupsAndLateAttributes(): void
    {
        $router = App::make(Router::class);
        $pending = Route::prefix('unused');
    
        Route::get('/first', fn () => null);

        $pending->group(function (Router $group) use ($router): void {
            $this->assertSame($router, $group);
            $group->prefix('/v1')->group(function (Router $inner): void {
                Route::get('/one', fn () => null)->name('one');
                $inner->get('/two', fn () => null)->name('two');
            })->name('v1');
        })->name('api')->prefix('/api');

        Route::prefix('ignored');

        $this->assertSame(['/first', '/api/v1/one', '/api/v1/two'], array_column($router->toArray(), 1));
        $this->assertSame('/api/v1/one', $router->pathForName('api.v1.one'));
        $this->assertSame('/api/v1/two', $router->pathForName('api.v1.two'));
    }

    public function testFailedGroupRollsBackOnlyItsDeclarationsAndRestoresContext(): void
    {
        $router = new Router();
        $error = new LogicException('broken');
        $router->prefix('outer')->group(function (Router $router) use ($error): void {
            $router->get('before', fn () => null);

            try {
                $router->prefix('failed')->group(function (Router $inner) use ($error): void {
                    $inner->get('discard', fn () => null);
                    $inner->group(fn (Router $nested) => $nested->get('also-discard', fn () => null));

                    throw $error;
                });
                $this->fail('Expected the callback to throw.');
            } catch (LogicException $caught) {
                $this->assertSame($error, $caught);
            }

            $router->get('after', fn () => null);
        });

        $router->get('outside', fn () => null);
        $this->assertSame(['/outer/before', '/outer/after', '/outside'], array_column($router->toArray(), 1));
    }

    public function testFinalizationInsideAGroupLeavesRegistrationOpen(): void
    {
        $router = new Router();
        $router->prefix('api')->group(function (Router $inner): void {
            try {
                $inner->finalize();
                $this->fail('Expected finalization inside a group to fail.');
            } catch (LogicException $error) {
                $this->assertStringContainsString('active group', $error->getMessage());
            }

            $inner->get('inside', fn () => null);
        });

        $router->get('outside', fn () => null);

        $compiled = $router->finalize();

        $this->assertSame(['/api/inside', '/outside'], array_column($compiled->routes, 'path'));
        $this->assertSame($compiled, $router->snapshot());
    }

    public function testCompilationCanBeRetriedAndOnlySuccessFreezesBuilders(): void
    {
        $router = new Router();
        $group = $router->prefix('admin')->group(function (Router $inner): void {
            $inner->get('users', fn () => null)->name('index');
        });
        $route = $router->post('create', fn () => null)->name('index');

        try {
            $router->finalize();
            $this->fail('Expected a duplicate name.');
        } catch (LogicException $error) {
            foreach (['index', 'GET /admin/users', 'POST /create'] as $detail) {
                $this->assertStringContainsString($detail, $error->getMessage());
            }
        }

        $route->name('0');
        $group->prefix('api');
        $compiled = $router->finalize();

        $this->assertSame($compiled, $router->finalize());
        $this->assertSame('/create', $router->pathForName('0'));
        $this->assertSame('/api/users', $router->pathForName('index'));

        foreach ([
            fn () => $route->name('late'),
            fn () => $route->middleware(AcceptJsonResponses::class),
            fn () => $group->prefix('late'),
            fn () => $group->name('late'),
            fn () => $group->middleware(AcceptJsonResponses::class),
            fn () => $group->group(fn () => null),
            fn () => $router->get('late', fn () => null),
        ] as $change) {
            try {
                $change();
                $this->fail('Expected a frozen router.');
            } catch (LogicException $error) {
                $this->assertStringContainsString('closed', $error->getMessage());
            }
        }
    }

    public function testUnionAndIntersectionTypesAreResolved(): void
    {
        $router = new Router();
        $router->get('/union', fn (Request|string $request): null => null);
        $router->get('/intersection', fn (Request&\Phenix\Contracts\Arrayable $request): null => null);

        $this->assertInstanceOf(RequestHandler::class, $router->toArray()[0][2]);
        $router->get('/invalid', fn (string|int $request): null => null);
        $this->expectException(InvalidArgumentException::class);
        $router->finalize();
    }

    public function testRepeatedListingsPreserveDeclarationOrderWithoutReplayingGroups(): void
    {
        $router = App::make(Router::class);
        $calls = 0;

        Route::get('first', fn () => null);

        $group = Route::prefix('api')->group(function () use (&$calls): void {
            ++$calls;

            Route::get('before', fn () => null);

            Route::prefix('nested')->group(function () use (&$calls): void {
                ++$calls;
                Route::get('zero', fn () => null)->name('0');
            });

            Route::get('after', fn () => null);
        });

        Route::get('last', fn () => null);

        $this->assertSame(2, $calls);
        $snapshot = $router->snapshot();
        $expected = ['/first', '/api/before', '/api/nested/zero', '/api/after', '/last'];

        for ($i = 0; $i < 2; ++$i) {
            $this->assertSame('/api/nested/zero', $router->pathForName('0'));
            $listing = $this->phenix('route:list', ['--json' => true]);
            $listing->assertCommandIsSuccessful();
            $rows = json_decode($listing->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($expected, array_column($rows, 'path'));
        }

        $group->prefix('v2');

        $this->assertSame($expected, array_column($snapshot->routes, 'path'));
        $this->assertSame('/v2/nested/zero', $router->finalize()->named['0']->path);
        $this->assertSame(2, $calls);
    }

    public static function httpMethods(): array
    {
        return [
            ['get', HttpMethod::GET],
            ['post', HttpMethod::POST],
            ['put', HttpMethod::PUT],
            ['patch', HttpMethod::PATCH],
            ['delete', HttpMethod::DELETE],
        ];
    }
}
