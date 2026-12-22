<?php

declare(strict_types=1);

namespace Tests\Feature\Session;

use Phenix\Database\Constants\Connection;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\Route;
use Phenix\Http\Request;
use Phenix\Http\Response;
use Phenix\Redis\ClientWrapper;
use Tests\TestCase;
use Throwable;

use function Amp\Redis\createRedisClient;

class SessionMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('app.key', Crypto::generateEncodedKey());
    }

    public function test_persists_data_between_http_requests_with_local_storage(): void
    {
        Config::set('session.driver', 'local');

        $this->registerRoutes();
        $this->app->run();

        $response = $this->get('/save')->assertOk();
        $setCookie = $response->getHeader('set-cookie');
        self::assertNotNull($setCookie);
        self::assertStringContainsString('HttpOnly', $setCookie);
        self::assertStringContainsString('SameSite=Lax', $setCookie);

        $cookie = explode(';', $setCookie, 2)[0];
        $this->get('/check', headers: ['Cookie' => $cookie])->assertOk();
    }

    public function test_emits_a_secure_cookie(): void
    {
        Config::set('session.secure', true);

        $this->registerRoutes();
        $this->app->run();

        $response = $this->get('/save')->assertOk();
        $setCookie = $response->getHeader('set-cookie');
        self::assertNotNull($setCookie);
        self::assertStringContainsString('HttpOnly', $setCookie);
        self::assertStringContainsString('; Secure', $setCookie);
    }

    public function test_persists_data_in_redis_with_the_configured_ttl(): void
    {
        $redis = new ClientWrapper(createRedisClient(getenv('REDIS_TEST_URI') ?: 'redis://127.0.0.1:6379/15'));

        try {
            $redis->execute('PING');
        } catch (Throwable $error) {
            self::markTestSkipped("A real Redis server is required: {$error->getMessage()}");
        }

        $this->app->swap(Connection::redis('default'), $redis);
        Config::set('session.driver', 'redis');
        Config::set('session.lifetime', 2);
        $this->registerRoutes();
        $this->app->run();

        $response = $this->get('/save')->assertOk();
        $setCookie = $response->getHeader('set-cookie');
        self::assertNotNull($setCookie);
        $cookie = explode(';', $setCookie, 2)[0];
        $id = explode('=', $cookie, 2)[1];
        $key = "session:{$id}";

        try {
            $this->get('/check', headers: ['Cookie' => $cookie])->assertOk();
            $ttl = $redis->execute('TTL', $key);
            self::assertIsInt($ttl);
            self::assertGreaterThan(60, $ttl);
            self::assertLessThanOrEqual(120, $ttl);
        } finally {
            $redis->execute('DEL', $key);
        }
    }

    private function registerRoutes(): void
    {
        Route::get('/save', static function (Request $request): Response {
            $request->session()->put('name', 'John Doe');

            return response()->plain('Saved');
        });

        Route::get('/check', static function (Request $request): Response {
            self::assertSame('John Doe', $request->session()->get('name'));

            return response()->plain('Found');
        });
    }
}
