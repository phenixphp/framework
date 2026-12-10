<?php

declare(strict_types=1);

namespace Phenix\Cache\Stores;

use Closure;
use InvalidArgumentException;
use Phenix\Cache\CacheStore;
use Phenix\Cache\Contracts\AtomicCounter;
use Phenix\Cache\Tasks\FileCacheOperation;
use Phenix\Crypto\AppKey;
use Phenix\Crypto\Exceptions\MissingKeyException;
use Phenix\Facades\Config;
use Phenix\Facades\Worker;
use Phenix\Util\Date;

class FileStore extends CacheStore implements AtomicCounter
{
    public function __construct(
        protected string $path,
        protected string $prefix = '',
        protected int $ttl = 60
    ) {
    }

    public function get(string $key, Closure|null $callback = null): mixed
    {
        $value = $this->operation('get', $key);

        if ($value === null && $callback !== null) {
            $computed = $callback();
            $encoded = base64_encode(serialize($computed));
            $expiresAt = Date::now()->addMinutes($this->ttl)->getTimestamp();
            $value = $this->operation('fill', $key, $encoded, $expiresAt);

            if ($value === $encoded) {
                return $computed;
            }
        }

        return $value === null ? null : unserialize(base64_decode((string) $value));
    }

    public function set(string $key, mixed $value, Date|null $ttl = null): void
    {
        $ttl ??= Date::now()->addMinutes($this->ttl);

        $this->operation('set', $key, base64_encode(serialize($value)), $ttl->getTimestamp());
    }

    public function forever(string $key, mixed $value): void
    {
        $this->operation('set', $key, base64_encode(serialize($value)));
    }

    public function has(string $key): bool
    {
        return $this->operation('has', $key) !== null;
    }

    public function delete(string $key): void
    {
        $this->operation('delete', $key);
    }

    public function clear(): void
    {
        $this->operation('clear');
    }

    public function getCounter(string $key): int
    {
        return (int) $this->operation('counter', $key);
    }

    public function incrementCounter(string $key, int $ttl): int
    {
        if ($ttl < 1) {
            throw new InvalidArgumentException('Counter TTL must be greater than zero.');
        }

        return (int) $this->operation('increment', $key, ttl: $ttl);
    }

    public function resetCounter(string $key): void
    {
        $this->delete($key);
    }

    protected function filename(string $key): string
    {
        return $this->path . DIRECTORY_SEPARATOR . sha1($this->prefix . $key) . '.cache';
    }

    private function operation(
        string $operation,
        string|null $key = null,
        string|null $value = null,
        int|null $expiresAt = null,
        int $ttl = 0,
    ): string|int|null {
        $appKey = Config::get('app.key');

        if (empty($appKey) || AppKey::decode((string) $appKey) === '') {
            throw new MissingKeyException('The application key is not set.');
        }

        $task = new FileCacheOperation(
            $this->path,
            $operation,
            (string) $appKey,
            $key === null ? null : $this->filename($key),
            $value,
            $expiresAt,
            $ttl,
            $operation === 'counter' || $operation === 'increment' ? Config::get('app.previous_key') : null,
        );

        return Worker::submit($task)->await()->output();
    }
}
