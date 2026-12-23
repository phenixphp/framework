<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\HttpServer;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\Router as AmpRouter;
use Closure;
use League\Uri\Http;
use Phenix\App;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Http\Request;
use Phenix\Http\Response;
use Phenix\Routing\Router;
use Phenix\Routing\UrlGenerator;
use Psr\Log\NullLogger;
use ReflectionClass;
use Tests\TestCase;
use Tests\Unit\Routing\Internal\AbstractItemController;
use Tests\Unit\Routing\Internal\ItemActions;
use Tests\Unit\Routing\Internal\ItemController;
use Tests\Unit\Routing\Internal\RecordingMiddleware;

use function Amp\ByteStream\buffer;
use function Amp\Http\Server\Middleware\stackMiddleware;

class RouteDispatchTest extends TestCase
{
    public static function contracts(): iterable
    {
        yield 'interface' => [ItemActions::class, Middleware::class];
        yield 'abstract class' => [AbstractItemController::class, RecordingMiddleware::class];
    }

    /** @dataProvider contracts */
    public function testGeneratedPathDispatchesThroughTheMiddlewareStack(string $controller, string $middleware): void
    {
        $router = App::make(Router::class);
        Config::set('app.key', Crypto::generateEncodedKey());
        $events = [];
        $record = function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $stop = null;
        $router->prefix('api')->middleware(new RecordingMiddleware('outer', $record))->group(function (Router $router) use ($record, &$stop): void {
            $router->middleware(new RecordingMiddleware('inner', $record))->group(function (Router $router) use ($record): void {
                $router->get('/items/{id:[0-9]{2}(?=\.json)}.json[/{slug}]', function (Request $request) use ($record): Response {
                    $record('handler');

                    return response()->plain((string) $request->route()->get('id'));
                })->name('item')->middleware(new RecordingMiddleware('route', $record));
            });
            $stop = $router->get('/stop', fn (): Response => response()->plain('Unexpected'))->name('stop');
        });
        $router->get('/outside', fn (): Response => response()->plain('Outside'));

        $this->assertSame('/api/stop', $router->pathForName('stop'));
        $stop->middleware(new RecordingMiddleware('stop', $record));

        $router->post('/create/{id:[0-9]+}', [$controller, 'store'])
            ->name('store')->middleware($middleware);

        $this->app->register($controller, function () use ($record): ItemController {
            $record('controller');

            return new ItemController($record);
        });
        $this->app->register($middleware, function () use ($record): RecordingMiddleware {
            $record('middleware');

            return new RecordingMiddleware('class', $record);
        });

        $table = $this->phenix('route:list');
        $table->assertCommandIsSuccessful();
        $shortName = (new ReflectionClass($controller))->getShortName();
        $this->assertStringContainsString("{$shortName}@store", $table->getDisplay());

        $listing = $this->phenix('route:list', ['--json' => true]);
        $listing->assertCommandIsSuccessful();
        $routes = json_decode($listing->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['item', 'stop', null, 'store'], array_column($routes, 'name'));
        $this->assertSame('Closure', $routes[0]['action']);
        $this->assertSame(['id', 'slug'], $routes[0]['params']);
        $this->assertSame(['id' => '[0-9]{2}(?=\.json)'], $routes[0]['constraints']);
        $this->assertSame("{$controller}@store", $routes[3]['action']);
        $this->assertSame([$middleware], $routes[3]['middlewares']);

        $server = $this->createMock(HttpServer::class);
        $start = null;
        $server->method('onStart')->willReturnCallback(function (Closure $callback) use (&$start): void {
            $start = $callback;
        });

        $dispatcher = new AmpRouter($server, new NullLogger(), new DefaultErrorHandler());

        $compiled = $router->finalize();
        $this->assertSame([], $events);
        $compiled->install($dispatcher);
        $this->assertSame(['controller', 'middleware'], $events);
        $events = [];

        $dispatcher->addMiddleware(new RecordingMiddleware('router', $record));
        $handler = stackMiddleware($dispatcher, new RecordingMiddleware('global', $record));

        $start();

        $request = fn (string $method, string $path): ServerRequest => new ServerRequest(
            $this->createMock(Client::class),
            $method,
            Http::new("http://localhost{$path}")
        );

        $urls = new UrlGenerator($router);
        $path = $urls->route($routes[0]['name'], ['id' => 42, 'slug' => 'café'], false);
        $response = $handler->handleRequest($request('GET', $path));
        $this->assertSame('42', buffer($response->getBody()));
        $this->assertSame([
            '+global', '+router', '+outer', '+inner', '+route', 'handler',
            '-route', '-inner', '-outer', '-router', '-global',
        ], $events);

        $events = [];
        $this->assertSame(403, $handler->handleRequest($request('GET', '/api/stop'))->getStatus());
        $this->assertSame(['+global', '+router', '+outer', '+stop', '-stop', '-outer', '-router', '-global'], $events);

        $events = [];
        $this->assertSame(200, $handler->handleRequest($request('GET', '/outside'))->getStatus());
        $this->assertSame(['+global', '+router', '-router', '-global'], $events);
        $this->assertSame(404, $handler->handleRequest($request('GET', '/api/items/abc'))->getStatus());
        $this->assertSame(405, $handler->handleRequest($request('POST', $path))->getStatus());

        $events = [];
        $signed = $urls->signedRoute($routes[3]['name'], ['id' => 7], absolute: false);
        $post = $request($routes[3]['method'], $signed);
        $this->assertTrue($urls->hasValidSignature($post, false));
        $post->setHeader('Content-Type', 'application/json');
        $post->setBody('{}');
        $this->assertSame(422, $handler->handleRequest($post)->getStatus());
        $this->assertNotContains('store', $events);

        $events = [];
        $post = $request('POST', $signed);
        $post->setHeader('Content-Type', 'application/json');
        $post->setBody('{"name":"Phenix","email":"user@example.com"}');
        $this->assertSame('7', buffer($handler->handleRequest($post)->getBody()));
        $this->assertSame(['+global', '+router', '+class', 'store', '-class', '-router', '-global'], $events);
    }
}
