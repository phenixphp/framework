<?php

declare(strict_types=1);

use Phenix\Auth\AuthenticationManager;
use Phenix\Cache\Constants\Store;
use Phenix\Database\Constants\Connection;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Redis\ClientWrapper;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;
use function Amp\Redis\createRedisClient;

it('counts concurrent failures and resets or expires the same authentication counter', function (Store $store): void {
    if ($store === Store::REDIS) {
        $redis = new ClientWrapper(createRedisClient(getenv('REDIS_TEST_URI') ?: 'redis://127.0.0.1:6379/15'));

        try {
            $redis->execute('PING');
        } catch (Throwable $exception) {
            $this->markTestSkipped('A real Redis server is required: ' . $exception->getMessage());
        }

        $this->app->swap(Connection::redis('default'), $redis);
    }

    Config::set('app.key', Crypto::generateEncodedKey());
    Config::set('cache.default', $store->value);
    Config::set('auth.tokens.rate_limit.window', 300);

    $auth = new AuthenticationManager();
    $key = bin2hex(random_bytes(8));
    expect($auth->getAttempts($key))->toBe(0);

    try {
        $attempts = [];

        for ($i = 0; $i < 12; $i++) {
            $attempts[] = async(fn () => (new AuthenticationManager())->increaseAttempts($key));
        }

        await($attempts);
        expect($auth->getAttempts($key))->toBe(12);

        await([
            async(fn () => $auth->resetAttempts($key)),
            async(fn () => $auth->increaseAttempts($key)),
        ]);

        expect($auth->getAttempts($key))->toBeIn([0, 1]);

        $auth->resetAttempts($key);
        Config::set('auth.tokens.rate_limit.window', 1);
        $auth->increaseAttempts($key);

        expect($auth->getAttempts($key))->toBe(1);

        delay(2.1);

        expect($auth->getAttempts($key))->toBe(0);

        $auth->increaseAttempts($key);

        expect($auth->getAttempts($key))->toBe(1);
    } finally {
        $auth->resetAttempts($key);
    }
})->with([Store::LOCAL, Store::REDIS, Store::FILE]);
