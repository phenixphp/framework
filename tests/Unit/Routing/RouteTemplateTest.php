<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use InvalidArgumentException;
use Phenix\Routing\Router;
use Phenix\Routing\RouteTemplate;
use PHPUnit\Framework\TestCase;

class RouteTemplateTest extends TestCase
{
    public function testPatternAndOptionalParametersAreSharedWithRouteMetadata(): void
    {
        $path = '/items/{item-id:[0-9]{2}}[/{label}]';
        $router = new Router();
        $router->get($path, fn (): null => null);

        $this->assertSame(['item-id', 'label'], $router->toArray()[0][5]);

        $parameters = ['item-id' => 42];
        $this->assertSame('/items/42', RouteTemplate::render($path, $parameters));

        $parameters = ['item-id' => 42, 'label' => 'café', 'q' => 0];
        $this->assertSame('/items/42/caf%C3%A9', RouteTemplate::render($path, $parameters));
        $this->assertSame(['q' => 0], $parameters);

        $parameters = ['item-id' => 'abc'];
        $this->expectException(InvalidArgumentException::class);
        RouteTemplate::render($path, $parameters);
    }

    public function test_patterns_are_checked_in_the_selected_route_context(): void
    {
        $parameters = ['id' => 42, 'q' => 'search'];
        $this->assertSame('/items/42.json', RouteTemplate::render('/items/{id:[0-9]+(?=\.json)}.json', $parameters));
        $this->assertSame(['q' => 'search'], $parameters);

        $parameters = ['id' => 42, 'tab' => 'café'];
        $this->assertSame(
            '/items/42/edit/caf%C3%A9',
            RouteTemplate::render('/items/{id:(?<=/items/)(?:[0-9]{2})(?=/edit)}[/edit/{tab}]', $parameters),
        );
    }

    /** @dataProvider nonMatchingRoutes */
    public function test_rejects_generated_paths_that_do_not_round_trip(string $path, array $parameters): void
    {
        $this->expectException(InvalidArgumentException::class);
        RouteTemplate::render($path, $parameters);
    }

    public static function nonMatchingRoutes(): iterable
    {
        yield ['/items/{id:[0-9]+$}.json', ['id' => 42]];
        yield ['/files/{name}[.{ext}]', ['name' => 'foo', 'ext' => 'txt']];
        yield ['/pair/{x}-{y}', ['x' => 'a', 'y' => 'b-c']];
    }

    public function test_compiled_template_is_shared_after_finalization(): void
    {
        $router = new Router();
        $path = '/files/{name:[^.]+}[.{ext}]';
        $router->get($path, fn (): null => null)->name('files');
        $compiled = $router->finalize();
        $template = $router->templateForPath($path);
        $parameters = ['name' => 'foo'];
        $this->assertSame('/files/foo', $template->renderPath($parameters));

        $parameters = ['name' => 'bar', 'ext' => 'txt', 'page' => 2];
        $this->assertSame($template, $router->templateForPath($path));
        $this->assertSame('/files/bar.txt', $template->renderPath($parameters));
        $this->assertSame(['page' => 2], $parameters);

        $this->assertSame($template, $compiled->named['files']->template);
    }

    public function testRequiredParameterMustBeProvided(): void
    {
        $parameters = [];

        $this->expectException(InvalidArgumentException::class);
        RouteTemplate::render('/items/{id}', $parameters);
    }

    public function testOptionalParametersMustBeProvidedInOrder(): void
    {
        $path = '/items[/{category}[/{page:[0-9]+}]]';
        $parameters = [];
        $this->assertSame('/items', RouteTemplate::render($path, $parameters));

        $parameters = ['category' => 'books'];
        $this->assertSame('/items/books', RouteTemplate::render($path, $parameters));

        $parameters = ['category' => 'books', 'page' => 2];
        $this->assertSame('/items/books/2', RouteTemplate::render($path, $parameters));

        $parameters = ['page' => 2];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route parameter [page] requires the preceding optional parameters.');
        RouteTemplate::render($path, $parameters);
    }
}
