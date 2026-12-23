<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use Closure;
use InvalidArgumentException;
use Phenix\Routing\Router;
use PHPUnit\Framework\TestCase;

class RouteCompilerTest extends TestCase
{
    /** @dataProvider invalidRoutes */
    public function testRejectsInvalidRoutes(string $path, Closure|array $handler, string|null $previous = null): void
    {
        $router = new Router();

        if ($previous !== null) {
            $router->get($previous, fn () => null);
        }

        $router->get($path, $handler);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("GET {$path}");
        $router->finalize();
    }

    public static function invalidRoutes(): iterable
    {
        $handler = fn () => null;

        yield 'duplicate' => ['/items', $handler, 'items/'];
        yield 'equivalent' => ['/items/{slug}', $handler, '/items/{id}'];
        yield 'shadowed' => ['/items/new', $handler, '/items[/{id}]'];
        yield 'optional collision' => ['/items[/{id}]', $handler, '/items'];
        yield 'redirect' => ['/items/?', $handler, '/items'];
        yield 'invalid regex' => ['/items[/{id:[}]', $handler];
        yield 'empty pattern' => ['/items/{id:}', $handler];
        yield 'capture' => ['/items/{id:(\d+)}', $handler];
        yield 'placeholder' => ['/items/{id', $handler];
        yield 'optional' => ['/items[/{id}', $handler];
        yield 'invalid handler' => ['/items', []];
        yield 'missing method' => ['/items', [WelcomeController::class, 'missing']];
        yield 'extra required parameter' => ['/items', fn ($one, $two) => null];
    }

    public function testAnonymousRoutesCanShareAPathAcrossMethods(): void
    {
        $router = new Router();
        $router->get('items', fn () => null);
        $router->post('items', fn () => null);

        $compiled = $router->finalize();
        $this->assertSame([], $compiled->named);
        $this->assertSame($compiled->routes[0]->template, $compiled->routes[1]->template);
    }
}
