<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use Amp\Http\Server\Middleware;
use ArrayObject;
use InvalidArgumentException;
use LogicException;
use Phenix\Routing\Router;
use RuntimeException;
use Tests\TestCase;
use Tests\Unit\Routing\Internal\AbstractItemController;
use Tests\Unit\Routing\Internal\AbstractMiddleware;
use Tests\Unit\Routing\Internal\ItemActions;
use Tests\Unit\Routing\Internal\ItemController;
use Tests\Unit\Routing\Internal\RecordingMiddleware;

class RouteBindingTest extends TestCase
{
    public function testRejectsUnrelatedMiddlewareEvenWhenItImplementsMiddleware(): void
    {
        $this->app->register(AcceptJsonResponses::class, new RecordingMiddleware('other', fn () => null));
        $router = new Router();
        $router->get('items', fn () => null)->middleware(AcceptJsonResponses::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('~GET /items.*AcceptJsonResponses.*RecordingMiddleware~');
        $router->toArray();
    }

    public function testRejectsAnUnrelatedController(): void
    {
        $this->app->register(WelcomeController::class, new ArrayObject());
        $router = new Router();
        $router->get('items', [WelcomeController::class, 'index']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('~GET /items.*WelcomeController.*ArrayObject~');
        $router->toArray();
    }

    public static function missingBindings(): iterable
    {
        yield 'interface' => [ItemActions::class, true];
        yield 'abstract controller' => [AbstractItemController::class, true];
        yield 'abstract middleware' => [AbstractMiddleware::class, false];
        yield 'middleware interface' => [Middleware::class, false];
        yield 'required constructor arguments' => [RecordingMiddleware::class, false];
    }

    /** @dataProvider missingBindings */
    public function testMissingBindingsFailOnlyDuringResolution(string $type, bool $controller): void
    {
        $router = new Router();

        if ($controller) {
            $router->post('items', [$type, 'store']);
        } else {
            $router->post('items', fn () => null)->middleware($type);
        }

        $router->finalize();
        $this->expectException(LogicException::class);
        $quoted = preg_quote($type, '~');
        $this->expectExceptionMessageMatches("~POST /items.*{$quoted}~");
        $router->toArray();
    }

    public function testResolvesConcreteControllerAndPreservesCompatibleMiddlewareInstances(): void
    {
        $controller = new ItemController(fn () => null);
        $this->app->register(ItemController::class, $controller);
        $subclass = $this->createMock(AcceptJsonResponses::class);
        $this->app->register(AcceptJsonResponses::class, $subclass);
        $instance = new RecordingMiddleware('outer', fn () => null);
        $router = new Router();
        $router->post('items', [ItemController::class, 'store'])->middleware([$instance, AcceptJsonResponses::class]);

        $this->assertSame([$instance, $subclass], $router->toArray()[0][3]);
    }

    public function testFactoryFailureKeepsItsCause(): void
    {
        $error = new RuntimeException('factory failed');
        $this->app->register(WelcomeController::class, fn () => throw $error);
        $router = new Router();
        $router->get('items', [WelcomeController::class, 'index']);

        $this->expectExceptionObject($error);
        $router->toArray();
    }

    public function testPrivateActionsAreRejectedDuringCompilation(): void
    {
        $router = new Router();
        $router->get('items', [AcceptJsonResponses::class, 'acceptHtml']);

        $this->expectException(InvalidArgumentException::class);
        $router->snapshot();
    }
}
