<?php

declare(strict_types=1);

use Amp\Parallel\Worker\TaskFailureException;
use Amp\Process\Process;
use Phenix\Auth\AuthenticationManager;
use Phenix\Cache\Constants\Store;
use Phenix\Cache\Contracts\AtomicCounter;
use Phenix\Crypto\Exceptions\MissingKeyException;
use Phenix\Facades\Cache;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\File;
use Phenix\Util\Date;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

beforeEach(function (): void {
    Config::set('app.key', Crypto::generateEncodedKey());

    Config::set('cache.default', Store::FILE->value);

    Cache::clear();
});

it('stores and retrieves a value', function (): void {
    Cache::set('alpha', ['x' => 1]);

    expect(Cache::has('alpha'))->toBeTrue();
    expect(Cache::get('alpha'))->toEqual(['x' => 1]);
});

it('serializes concurrent file counter increments and resets', function (): void {
    $store = Cache::store();
    expect($store)->toBeInstanceOf(AtomicCounter::class);

    $increments = [];
    for ($i = 0; $i < 20; $i++) {
        $increments[] = async(fn (): int => $store->incrementCounter('counter', 300));
    }

    await($increments);

    expect($store->getCounter('counter'))->toBe(20);

    $store->resetCounter('counter');
    expect($store->getCounter('counter'))->toBe(0);
});

it('expires file counters and starts a new window on the next increment', function (): void {
    $store = Cache::store();
    $store->incrementCounter('expiring-counter', 1);

    delay(2);

    expect($store->getCounter('expiring-counter'))->toBe(0)
        ->and($store->incrementCounter('expiring-counter', 300))->toBe(1);
});

it('rejects tampered file counter payloads', function (): void {
    $store = Cache::store();
    $store->incrementCounter('tampered-counter', 300);
    $path = Config::get('cache.stores.file.path');
    $files = glob($path . DIRECTORY_SEPARATOR . '*.cache');
    expect($files)->toHaveCount(1);

    $data = json_decode(file_get_contents($files[0]), true);
    $data['value'] = base64_encode(serialize(999));
    file_put_contents($files[0], json_encode($data));

    $store->getCounter('tampered-counter');
})->throws(TaskFailureException::class, 'Invalid counter signature.');

it('keeps the event loop responsive while a file counter lock is held', function (): void {
    $store = Cache::store();
    $store->incrementCounter('locked-counter', 300);
    $files = glob(Config::get('cache.stores.file.path') . DIRECTORY_SEPARATOR . '*.cache');
    expect($files)->toHaveCount(1);

    $bucket = substr(basename($files[0]), 0, 2);
    $lock = fopen(dirname($files[0]) . DIRECTORY_SEPARATOR . ".cache-{$bucket}.lock", 'c');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();

    try {
        $pending = async(fn (): int => $store->incrementCounter('locked-counter', 300));
        delay(0.1);
        expect($pending->isComplete())->toBeFalse();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    expect($pending->await())->toBe(2);
});

it('computes value via callback on miss', function (): void {
    $value = Cache::get('beta', static fn (): string => 'generated');

    expect($value)->toBe('generated');
    expect(Cache::has('beta'))->toBeTrue();
});

it('expires values using ttl', function (): void {
    Cache::set('temp', 'soon-gone', Date::now()->addSeconds(1));

    delay(2);

    expect(Cache::has('temp'))->toBeFalse();
    expect(Cache::get('temp'))->toBeNull();
});

it('deletes single value', function (): void {
    Cache::set('gamma', 42);
    Cache::delete('gamma');

    expect(Cache::has('gamma'))->toBeFalse();
});

it('clears all values', function (): void {
    Cache::set('a', 1);
    Cache::set('b', 2);

    Cache::clear();

    expect(Cache::has('a'))->toBeFalse();
    expect(Cache::has('b'))->toBeFalse();
});

it('stores forever without expiration', function (): void {
    Cache::forever('perm', 'always');

    delay(0.5);

    expect(Cache::get('perm'))->toBe('always');
});

it('stores with default ttl roughly one hour', function (): void {
    Cache::set('delta', 'value');

    $files = glob(Config::get('cache.stores.file.path') . '/*.cache');
    $file = $files[0] ?? null;

    expect($file)->not()->toBeNull();

    $data = json_decode(file_get_contents($file), true);

    expect($data['expires_at'])->toBeGreaterThan(time() + 3500);
    expect($data['expires_at'])->toBeLessThan(time() + 3700);
});

it('remembers value when cache is empty', function (): void {
    $callCount = 0;

    $value = Cache::remember('remember_key', Date::now()->addMinutes(5), function () use (&$callCount): string {
        $callCount++;

        return 'computed_value';
    });

    expect($value)->toBe('computed_value');
    expect($callCount)->toBe(1);
    expect(Cache::has('remember_key'))->toBeTrue();
});

it('remembers value when cache exists', function (): void {
    Cache::set('remember_key', 'cached_value', Date::now()->addMinutes(5));

    $callCount = 0;

    $value = Cache::remember('remember_key', Date::now()->addMinutes(5), function () use (&$callCount): string {
        $callCount++;

        return 'computed_value';
    });

    expect($value)->toBe('cached_value');
    expect($callCount)->toBe(0);
});

it('remembers forever when cache is empty', function (): void {
    $callCount = 0;

    $value = Cache::rememberForever('forever_key', function () use (&$callCount): string {
        $callCount++;

        return 'forever_value';
    });

    expect($value)->toBe('forever_value');
    expect($callCount)->toBe(1);
    expect(Cache::has('forever_key'))->toBeTrue();

    delay(0.5);

    expect(Cache::get('forever_key'))->toBe('forever_value');
});

it('remembers forever when cache exists', function (): void {
    Cache::forever('forever_key', 'existing_value');

    $callCount = 0;

    $value = Cache::rememberForever('forever_key', function () use (&$callCount): string {
        $callCount++;

        return 'new_value';
    });

    expect($value)->toBe('existing_value');
    expect($callCount)->toBe(0);
});

it('tries to get expired cache and callback', function (): void {
    Cache::set('short_lived', 'to_expire', Date::now()->addSeconds(1));

    delay(2);

    $callCount = 0;

    $value = Cache::get('short_lived', function () use (&$callCount): string {
        $callCount++;

        return 'refreshed_value';
    });

    expect($value)->toBe('refreshed_value');
    expect($callCount)->toBe(1);
});

it('handles corrupted cache file gracefully', function (): void {
    $cachePath = Config::get('cache.stores.file.path');
    $prefix = Config::get('cache.prefix');

    $filename = $cachePath . DIRECTORY_SEPARATOR . sha1("{$prefix}corrupted") . '.cache';

    File::put($filename, 'not a valid json');

    $callCount = 0;

    $value = Cache::get('corrupted', function () use (&$callCount): string {
        $callCount++;

        return 'fixed_value';
    });

    expect($value)->toBe('fixed_value');
    expect($callCount)->toBe(1);
    expect(Cache::has('corrupted'))->toBeTrue();
});

it('rejects unsigned serialized cache payloads', function (): void {
    $cachePath = Config::get('cache.stores.file.path');
    $prefix = Config::get('cache.prefix');

    $filename = $cachePath . DIRECTORY_SEPARATOR . sha1("{$prefix}unsigned") . '.cache';

    File::put($filename, json_encode([
        'expires_at' => time() + 3600,
        'value' => base64_encode(serialize(new stdClass())),
    ], JSON_THROW_ON_ERROR));

    $callCount = 0;

    $value = Cache::get('unsigned', function () use (&$callCount): string {
        $callCount++;

        return 'safe_value';
    });

    expect($value)->toBe('safe_value');
    expect($callCount)->toBe(1);
});

it('handles corrupted trying to check cache exists', function (): void {
    $cachePath = Config::get('cache.stores.file.path');
    $prefix = Config::get('cache.prefix');

    $filename = $cachePath . DIRECTORY_SEPARATOR . sha1("{$prefix}corrupted") . '.cache';

    File::put($filename, 'not a valid json');

    expect(Cache::has('corrupted'))->toBeFalse();
});

it('coordinates regular cache operations with the file counter lock', function (string $operation, int $expected): void {
    $store = Cache::store();
    $store->incrementCounter('shared', 300);
    $files = glob(Config::get('cache.stores.file.path') . DIRECTORY_SEPARATOR . '*.cache');
    $bucket = substr(basename($files[0]), 0, 2);
    $lock = fopen(dirname($files[0]) . DIRECTORY_SEPARATOR . ".cache-{$bucket}.lock", 'c');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();

    try {
        $pending = async(fn () => match ($operation) {
            'get' => Cache::get('shared'),
            'has' => Cache::has('shared'),
            'set' => Cache::set('shared', 10),
            'delete' => Cache::delete('shared'),
        });
        delay(0.1);
        expect($pending->isComplete())->toBeFalse();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    $pending->await();
    expect($store->getCounter('shared'))->toBe($expected);
})->with([
    'get' => ['get', 1],
    'has' => ['has', 1],
    'set' => ['set', 10],
    'delete' => ['delete', 0],
]);

it('does not revive stale filesystem status after worker deletions and rewrites', function (): void {
    Cache::set('shared', 3);
    $store = Cache::store();
    $path = Config::get('cache.stores.file.path');
    $files = glob($path . DIRECTORY_SEPARATOR . '*.cache');
    expect(File::isFile($files[0]))->toBeTrue();

    $store->resetCounter('shared');
    expect(Cache::get('shared'))->toBeNull()->and(Cache::has('shared'))->toBeFalse();

    expect($store->incrementCounter('shared', 300))->toBe(1);
    expect(Cache::get('shared'))->toBe(1);
    Cache::forever('shared', 10);
    expect($store->incrementCounter('shared', 300))->toBe(11);

    Cache::delete('shared');
    expect($store->getCounter('shared'))->toBe(0);
    expect($store->incrementCounter('shared', 300))->toBe(1);

    Cache::clear();
    expect($store->getCounter('shared'))->toBe(0);
    expect($store->incrementCounter('shared', 300))->toBe(1);
});

it('coordinates clearing the directory with active cache operations', function (): void {
    $store = Cache::store();
    $store->incrementCounter('shared', 300);
    $path = Config::get('cache.stores.file.path');
    $lock = fopen($path . DIRECTORY_SEPARATOR . '.cache.lock', 'c');
    expect(flock($lock, LOCK_SH | LOCK_NB))->toBeTrue();

    try {
        $pending = async(fn () => Cache::clear());
        delay(0.1);
        expect($pending->isComplete())->toBeFalse();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    $pending->await();
    expect($store->getCounter('shared'))->toBe(0);
});

it('does not overwrite a counter created while its cache callback was running', function (): void {
    $store = Cache::store();

    expect(Cache::get('shared', function () use ($store): int {
        $store->incrementCounter('shared', 300);

        return 100;
    }))->toBe(1)->and($store->getCounter('shared'))->toBe(1);
});

it('shares file counters across independent PHP processes', function (): void {
    $script = <<<'PHP_CHILD'
require $argv[1];
$app = \Phenix\AppBuilder::build($argv[2]);
$configuration = \Phenix\Facades\Config::class;
$configuration::set('app.key', $argv[3]);
$configuration::set('cache.prefix', $argv[4]);
$configuration::set('cache.default', 'file');
$auth = new \Phenix\Auth\AuthenticationManager();
for ($i = 0; $i < 12; $i++) {
    $auth->increaseAttempts('shared');
}
PHP_CHILD;
    $command = [
        PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $script, '--',
        dirname(__DIR__, 3) . '/vendor/autoload.php',
        dirname(__DIR__, 2) . '/fixtures/application',
        Config::get('app.key'),
        Config::get('cache.prefix'),
    ];

    $first = Process::start($command);
    $second = Process::start($command);
    $auth = new AuthenticationManager();
    $auth->increaseAttempts('shared');

    expect($first->join())->toBe(0)->and($second->join())->toBe(0);
    expect($auth->getAttempts('shared'))->toBe(25);
    $auth->resetAttempts('shared');
    expect($auth->getAttempts('shared'))->toBe(0);
});

it('signs entries with the decoded application key and accepts legacy signatures', function (): void {
    Cache::set('legacy-key', 7);
    $files = glob(Config::get('cache.stores.file.path') . DIRECTORY_SEPARATOR . '*.cache');
    $payload = json_decode(file_get_contents($files[0]), true, flags: JSON_THROW_ON_ERROR);
    $message = "{$payload['value']}|{$payload['expires_at']}";
    $key = Config::get('app.key');

    expect($payload['mac'])->toBe(hash_hmac('sha256', $message, \Phenix\Crypto\Bin2Base64::decode($key)));

    $payload['mac'] = hash_hmac('sha256', $message, $key);
    file_put_contents($files[0], json_encode($payload, JSON_THROW_ON_ERROR));

    expect(Cache::get('legacy-key'))->toBe(7)
        ->and(Cache::store()->incrementCounter('legacy-key', 300))->toBe(8);

    $updated = json_decode(file_get_contents($files[0]), true, flags: JSON_THROW_ON_ERROR);
    $updatedMessage = "{$updated['value']}|{$updated['expires_at']}";
    expect($updated['mac'])->toBe(hash_hmac('sha256', $updatedMessage, \Phenix\Crypto\Bin2Base64::decode($key)));
});

it('rejects missing or empty application keys before accessing file cache', function (string|null $missingKey): void {
    $originalKey = Config::get('app.key');

    try {
        Config::set('app.key', $missingKey);

        expect(fn () => Cache::set('client', 1))->toThrow(MissingKeyException::class);
        expect(fn () => Cache::get('missing'))->toThrow(MissingKeyException::class);
    } finally {
        Config::set('app.key', $originalKey);
    }
})->with([null, '', 'base64:']);

it('uses raw 32-byte application keys consistently for file entries and counters', function (string $rawKey): void {
    Config::set('app.key', $rawKey);
    Cache::set('raw-key', 3);

    expect(Cache::get('raw-key'))->toBe(3)
        ->and(Cache::store()->incrementCounter('raw-key', 300))->toBe(4)
        ->and(Cache::store()->getCounter('raw-key'))->toBe(4);
})->with([
    'non-base64' => [str_repeat('!', 32)],
    'base64 alphabet' => [str_repeat('A', 32)],
    'contains colon' => [str_repeat('x', 31) . ':'],
]);
