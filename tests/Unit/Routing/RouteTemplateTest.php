<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use InvalidArgumentException;
use Phenix\Routing\Router;
use Phenix\Routing\RouteTemplate;
use PHPUnit\Framework\TestCase;

class RouteTemplateTest extends TestCase
{
    public function test_pattern_and_optional_parameters_are_shared_with_route_metadata(): void
    {
        $path = '/items/{item-id:[0-9]{2}}[/{label}]';
        $router = new Router();
        $router->get($path, fn () => null);

        self::assertSame(['item-id', 'label'], $router->toArray()[0][5]);

        $parameters = ['item-id' => 42];
        self::assertSame('/items/42', RouteTemplate::render($path, $parameters));

        $parameters = ['item-id' => 42, 'label' => 'café', 'q' => 0];
        self::assertSame('/items/42/caf%C3%A9', RouteTemplate::render($path, $parameters));
        self::assertSame(['q' => 0], $parameters);

        $parameters = ['item-id' => 'abc'];
        $this->expectException(InvalidArgumentException::class);
        RouteTemplate::render($path, $parameters);
    }

    public function test_required_parameter_must_be_provided(): void
    {
        $parameters = [];

        $this->expectException(InvalidArgumentException::class);
        RouteTemplate::render('/items/{id}', $parameters);
    }

    public function test_optional_parameters_must_be_provided_in_order(): void
    {
        $path = '/items[/{category}[/{page:[0-9]+}]]';
        $parameters = [];
        self::assertSame('/items', RouteTemplate::render($path, $parameters));

        $parameters = ['category' => 'books'];
        self::assertSame('/items/books', RouteTemplate::render($path, $parameters));

        $parameters = ['category' => 'books', 'page' => 2];
        self::assertSame('/items/books/2', RouteTemplate::render($path, $parameters));

        $parameters = ['page' => 2];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route parameter [page] requires the preceding optional parameters.');
        RouteTemplate::render($path, $parameters);
    }
}
