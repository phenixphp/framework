<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use Amp\Http\Server\RequestHandler;
use InvalidArgumentException;
use Phenix\Http\Constants\HttpMethod;
use Phenix\Http\Request;
use Phenix\Routing\Router;
use Tests\TestCase;
use Tests\Util\AssertRoute;

use function Amp\async;
use function Amp\delay;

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
                    $router->get('/items/', fn () => null)->name('index');
                });
            });
        });

        $route = $router->toArray()[0];

        self::assertSame('/api/items', $route[1]);
        self::assertSame('api.v1.index', $route[4]);
    }

    public function testRootRoutesWithAndWithoutPrefix(): void
    {
        $router = new Router();
        $router->get('/', fn () => null);
        $router->prefix('//api//')->group(function (Router $router): void {
            $router->get('/', fn () => null);
        });

        self::assertSame(['/', '/api'], array_column($router->toArray(), 1));
    }

    public function testLookupsReuseGroupsAndObserveBuilderChanges(): void
    {
        $router = new Router();
        $calls = 0;
        $route = null;
        $router->group(function (Router $router) use (&$calls, &$route): void {
            ++$calls;
            $route = $router->get('/items', fn () => null)->name('items');
        });

        self::assertSame('/items', $router->pathForName('items'));
        $route->name('renamed');
        self::assertSame('/items', $router->pathForName('renamed'));
        self::assertSame(1, $calls);
    }

    public function testUnionAndIntersectionTypesAreResolved(): void
    {
        $router = new Router();
        $router->get('/union', fn (Request|string $request) => null);
        $router->get('/intersection', fn (Request&\Phenix\Contracts\Arrayable $request) => null);

        self::assertInstanceOf(RequestHandler::class, $router->toArray()[0][2]);
        $this->expectException(InvalidArgumentException::class);
        $router->get('/invalid', fn (string|int $request) => null);
    }

    public function testConcurrentLookupsShareTheGroup(): void
    {
        $router = new Router();
        $calls = 0;
        $router->group(function (Router $router) use (&$calls): void {
            ++$calls;
            delay(0);
            $router->get('/zero', fn () => null)->name('0');
        });

        $first = async(fn () => $router->pathForName('0'));
        $second = async(fn () => $router->pathForName('0'));

        self::assertSame('/zero', $first->await());
        self::assertSame('/zero', $second->await());
        self::assertSame(1, $calls);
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
