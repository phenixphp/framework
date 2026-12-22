<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\HttpServer;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\Router as AmpRouter;
use Closure;
use League\Uri\Http;
use Phenix\Http\Request;
use Phenix\Routing\Router;
use Phenix\Routing\UrlGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Unit\Routing\Internal\RecordingMiddleware;

use function Amp\ByteStream\buffer;
use function Amp\Http\Server\Middleware\stackMiddleware;

class RouteDispatchTest extends TestCase
{
    public function test_generated_path_dispatches_through_the_middleware_stack(): void
    {
        $router = new Router();
        $events = [];
        $record = function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $router->prefix('api')->middleware(new RecordingMiddleware('outer', $record))->group(function (Router $router) use ($record): void {
            $router->middleware(new RecordingMiddleware('inner', $record))->group(function (Router $router) use ($record): void {
                $router->get('/items/{id:[0-9]{2}}[/{slug}]', function (Request $request) use ($record) {
                    $record('handler');

                    return response()->plain((string) $request->route()->get('id'));
                })->name('item')->middleware(new RecordingMiddleware('route', $record));
            });
            $router->get('/stop', fn () => response()->plain('Unexpected'))
                ->middleware(new RecordingMiddleware('stop', $record));
        });
        $router->get('/outside', fn () => response()->plain('Outside'));

        $server = $this->createMock(HttpServer::class);
        $start = null;
        $server->method('onStart')->willReturnCallback(function (Closure $callback) use (&$start): void {
            $start = $callback;
        });
        $dispatcher = new AmpRouter($server, new NullLogger(), new DefaultErrorHandler());

        foreach ($router->toArray() as [$method, $path, $handler, $middlewares]) {
            $dispatcher->addRoute($method->value, $path, stackMiddleware($handler, ...$middlewares));
        }

        $dispatcher->addMiddleware(new RecordingMiddleware('router', $record));
        $handler = stackMiddleware($dispatcher, new RecordingMiddleware('global', $record));
        $start();
        $request = fn (string $method, string $path) => new ServerRequest(
            $this->createMock(Client::class),
            $method,
            Http::new("http://localhost{$path}")
        );

        $path = $this->urls($router)->route('item', ['id' => 42, 'slug' => 'café'], false);
        $response = $handler->handleRequest($request('GET', $path));
        self::assertSame('42', buffer($response->getBody()));
        self::assertSame([
            '+global', '+router', '+outer', '+inner', '+route', 'handler',
            '-route', '-inner', '-outer', '-router', '-global',
        ], $events);

        $events = [];
        self::assertSame(403, $handler->handleRequest($request('GET', '/api/stop'))->getStatus());
        self::assertSame(['+global', '+router', '+outer', '+stop', '-stop', '-outer', '-router', '-global'], $events);

        $events = [];
        self::assertSame(200, $handler->handleRequest($request('GET', '/outside'))->getStatus());
        self::assertSame(['+global', '+router', '-router', '-global'], $events);
        self::assertSame(404, $handler->handleRequest($request('GET', '/api/items/abc'))->getStatus());
        self::assertSame(405, $handler->handleRequest($request('POST', $path))->getStatus());
    }

    private function urls(Router $router): UrlGenerator
    {
        return new class ($router) extends UrlGenerator {
            public function __construct(Router $routes)
            {
                $this->routes = $routes;
            }
        };
    }
}
