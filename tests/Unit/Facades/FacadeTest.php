<?php

declare(strict_types=1);

namespace Tests\Unit\Facades;

use Amp\Parallel\Worker\WorkerPool;
use BadMethodCallException;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Phenix\App;
use Phenix\Cache\CacheManager;
use Phenix\Cache\RateLimit\Middlewares\RateLimiter;
use Phenix\Cache\RateLimit\RateLimitManager;
use Phenix\Facades\Cache;
use Phenix\Facades\Http;
use Phenix\Facades\Log;
use Phenix\Facades\Queue;
use Phenix\Facades\Route;
use Phenix\Facades\Worker;
use Phenix\Http\Client\HttpClient;
use Phenix\Http\Client\HttpClientTestLogger;
use Phenix\Http\Client\Response;
use Phenix\Queue\QueueManager;
use Phenix\Routing\Router;
use Phenix\Runtime\Config;
use Phenix\Runtime\Log as RuntimeLog;
use Phenix\Tasks\QueuableTask;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FacadeTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function test_cache_expectations_accumulate_and_follow_the_current_binding(): void
    {
        $app = new App(__DIR__);
        $app->register(Config::class, new Config([]));
        $original = new CacheManager();
        $app->register(CacheManager::class, $original);

        Cache::shouldReceive('get')->with('first')->once()->andReturn(1);
        Cache::shouldReceive('get')->with('second')->once()->andReturn(2);
        Cache::shouldReceive('has')->with('first')->once()->andReturn(true);

        self::assertSame(1, Cache::get('first'));
        self::assertSame(2, Cache::get('second'));
        self::assertTrue(Cache::has('first'));

        $app->swap(CacheManager::class, $original);
        self::assertSame($original, App::make(CacheManager::class));

        $nextApp = new App(__DIR__);
        $nextApp->register(CacheManager::class, $original);
        self::assertSame($original, App::make(CacheManager::class));
    }

    public function test_http_expectations_survive_fluent_methods_and_allow_cleanup(): void
    {
        $app = new App(__DIR__);
        $app->register(HttpClient::class);
        $logger = new HttpClientTestLogger();
        $app->register(HttpClientTestLogger::class, $logger);

        $response = Mockery::mock(Response::class);
        $url = 'https://example.test/users';
        Http::expect('get')->with($url)->once()->andReturn($response);
        Http::expect('head')->with($url)->once()->andReturn($response);

        self::assertSame($response, Http::withHeaders(['Accept' => 'application/json'])->retry(0)->get($url));
        self::assertSame($response, Http::head($url));
        Http::resetFaking();
        self::assertCount(0, $logger->getRequestLog());
    }

    public function test_log_expectations_keep_the_configured_logger_and_propagate_exceptions(): void
    {
        $app = new App(__DIR__);
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        $app->register(Log::getKeyName(), new RuntimeLog($logger));

        Log::shouldReceive('info')->with('first')->once();
        Log::shouldReceive('warning')->with('second')->once();

        Log::info('first');
        Log::warning('second');
        Log::debug('real message', ['id' => 42]);
        self::assertCount(1, $handler->getRecords());
        self::assertSame('real message', $handler->getRecords()[0]->message);
        self::assertSame(['id' => 42], $handler->getRecords()[0]->context);

        $error = new RuntimeException('handler failed');
        $failingHandler = Mockery::mock(HandlerInterface::class);
        $failingHandler->shouldReceive('handle')->once()->andThrow($error);
        $logger->pushHandler($failingHandler);

        $this->expectExceptionObject($error);
        Log::debug('fails');
    }

    public function test_queue_forwards_named_arguments(): void
    {
        $app = new App(__DIR__);
        $manager = Mockery::mock(QueueManager::class);
        $app->register(QueueManager::class, $manager);
        $task = Mockery::mock(QueuableTask::class);
        $manager->shouldReceive('pushOn')->with('emails', $task)->once();
        $manager->shouldReceive('popChunk')->with(10, 'emails')->once()->andReturn([$task]);
        $manager->shouldReceive('pop')->with('emails')->once()->andReturn($task);

        Queue::pushOn(task: $task, queueName: 'emails');
        self::assertSame([$task], Queue::popChunk(queueName: 'emails', limit: 10));
        self::assertSame($task, Queue::pop(queueName: 'emails'));
    }

    public function test_route_group_preserves_the_middleware_instance(): void
    {
        $app = new App(__DIR__);
        $router = new Router();
        $app->register(Router::class, $router);
        $app->register(Config::class, new Config([]));
        $app->register(RateLimitManager::class);
        $limiter = RateLimiter::perMinute(5, 'auth:login');

        Route::middleware(middleware: $limiter)->group(static function (Router $group): void {
            $group->post('/login', static fn () => 'Login');
            $group->post('/authorize', static fn () => 'Authorize');
        });
        Route::get('/health', static fn () => 'OK');

        $routes = $router->toArray();
        self::assertCount(3, $routes);
        self::assertSame(['/login', '/authorize', '/health'], array_column($routes, 1));
        self::assertSame([[$limiter], [$limiter], []], array_column($routes, 3));
    }

    public function test_worker_supports_an_alternate_pool(): void
    {
        $app = new App(__DIR__);
        $pool = Mockery::mock(WorkerPool::class);
        $app->register(WorkerPool::class, $pool);
        $pool->shouldReceive('getWorkerCount')->once()->andReturn(4);

        self::assertSame(4, Worker::getWorkerCount());
        $this->expectException(BadMethodCallException::class);
        Worker::getWorkerLimit();
    }
}
