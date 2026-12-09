<?php

declare(strict_types=1);

use Amp\Redis\RedisException;
use Phenix\Cache\Stores\RedisStore;
use Phenix\Redis\ClientWrapper;

use function Amp\Redis\createRedisClient;

it('does not leave an unexpiring counter when Redis denies expiry', function (): void {
    $restrictedUri = getenv('REDIS_RESTRICTED_TEST_URI');

    if (! $restrictedUri) {
        $this->markTestSkipped('Set REDIS_RESTRICTED_TEST_URI to a Redis user allowed SET and INCR but denied EXPIRE.');
    }

    $admin = new ClientWrapper(createRedisClient(getenv('REDIS_TEST_URI') ?: 'redis://127.0.0.1:6379/15'));
    $restricted = new ClientWrapper(createRedisClient($restrictedUri));
    $key = 'phenix-acl-test:' . bin2hex(random_bytes(12));
    $store = new RedisStore($restricted);

    try {
        expect(fn () => $store->incrementCounter($key, 300))->toThrow(RedisException::class, 'expire');
        $value = $admin->execute('GET', $key);
        $ttl = $admin->execute('TTL', $key);

        expect($value)->toBeIn([null, '0'])
            ->and($ttl)->not()->toBe(-1);

        $admin->execute('SET', $key, 7, 'EX', 300);
        expect(fn () => $store->incrementCounter($key, 300))->toThrow(RedisException::class, 'expire');
        expect($admin->execute('GET', $key))->toBe('7')
            ->and($admin->execute('TTL', $key))->toBeGreaterThan(0);
    } finally {
        $admin->execute('DEL', $key);
    }
});
