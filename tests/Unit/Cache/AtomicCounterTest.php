<?php

declare(strict_types=1);

use Amp\Cache\LocalCache;
use Phenix\Cache\Stores\LocalStore;
use Phenix\Cache\Stores\RedisStore;
use Phenix\Redis\Contracts\Client;

use function Amp\async;
use function Amp\Future\await;

it('counts concurrent local increments without losing any', function (): void {
    $store = new LocalStore(new LocalCache());
    $increments = [];

    for ($i = 0; $i < 50; $i++) {
        $increments[] = async(fn (): int => $store->incrementCounter('client', 300));
    }

    await($increments);

    expect($store->getCounter('client'))->toBe(50);
});

it('isolates and resets local counters', function (): void {
    $store = new LocalStore(new LocalCache());

    $store->incrementCounter('first', 300);
    $store->incrementCounter('second', 300);
    $store->resetCounter('first');

    expect($store->getCounter('first'))->toBe(0)
        ->and($store->getCounter('second'))->toBe(1);

    $store->incrementCounter('first', 300);

    expect($store->getCounter('first'))->toBe(1);
});

it('atomically increments redis counters with the configured prefix and ttl', function (): void {
    $client = $this->createMock(Client::class);
    $client->expects($this->once())
        ->method('execute')
        ->with(
            'EVAL',
            $this->callback(fn (string $script): bool => str_contains($script, 'INCR') && str_contains($script, 'EXPIRE')),
            1,
            'prefix:client',
            300
        )
        ->willReturn(1);

    $store = new RedisStore($client, 'prefix:');

    expect($store->incrementCounter('client', 300))->toBe(1);
});

it('propagates Redis script permission failures during an increment', function (): void {
    $client = $this->createMock(Client::class);
    $client->expects($this->once())
        ->method('execute')
        ->with('EVAL', $this->anything(), 1, 'prefix:client', 300)
        ->willThrowException(new RuntimeException('NOPERM EVAL'));

    $store = new RedisStore($client, 'prefix:');

    expect(fn () => $store->incrementCounter('client', 300))->toThrow(RuntimeException::class, 'NOPERM EVAL');
});
