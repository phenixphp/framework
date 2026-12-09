<?php

declare(strict_types=1);

use Phenix\Cache\Tasks\FileCacheOperation;
use Phenix\Crypto\Bin2Base64;
use Phenix\Exceptions\RuntimeException;
use Phenix\Facades\Crypto;
use Tests\Internal\FakeCancellation;
use Tests\Internal\FakeChannel;

beforeEach(function (): void {
    $this->cacheDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phenix-cache-task-' . bin2hex(random_bytes(12));
    mkdir($this->cacheDirectory);
    $this->cacheFile = $this->cacheDirectory . DIRECTORY_SEPARATOR . 'entry.cache';
    $this->appKey = Crypto::generateEncodedKey();
});

afterEach(function (): void {
    foreach (scandir($this->cacheDirectory) as $name) {
        if ($name !== '.' && $name !== '..') {
            unlink($this->cacheDirectory . DIRECTORY_SEPARATOR . $name);
        }
    }

    rmdir($this->cacheDirectory);
});

function runFileCacheTask(object $test, string $operation, string|null $value = null, int|null $expiresAt = null, int $ttl = 300): mixed
{
    $filename = $operation === 'clear' ? null : $test->cacheFile;
    $task = new FileCacheOperation($test->cacheDirectory, $operation, $test->appKey, $filename, $value, $expiresAt, $ttl);

    return $task->run(new FakeChannel(), new FakeCancellation())->output();
}

it('reads writes fills increments and deletes entries with authenticated payloads', function (): void {
    $initial = base64_encode(serialize(4));
    $other = base64_encode(serialize(9));

    expect(runFileCacheTask($this, 'get'))->toBeNull()
        ->and(runFileCacheTask($this, 'counter'))->toBe(0);
    runFileCacheTask($this, 'set', $initial, time() + 300);
    expect(runFileCacheTask($this, 'get'))->toBe($initial)
        ->and(runFileCacheTask($this, 'has'))->toBe($initial)
        ->and(runFileCacheTask($this, 'fill', $other, time() + 300))->toBe($initial)
        ->and(runFileCacheTask($this, 'increment'))->toBe(5)
        ->and(runFileCacheTask($this, 'counter'))->toBe(5);

    runFileCacheTask($this, 'delete');
    expect(runFileCacheTask($this, 'get'))->toBeNull()
        ->and(runFileCacheTask($this, 'fill', $other, time() + 300))->toBe($other);

    runFileCacheTask($this, 'clear');
    expect(runFileCacheTask($this, 'counter'))->toBe(0);
});

it('expires authenticated entries and starts a new counter', function (): void {
    runFileCacheTask($this, 'set', base64_encode(serialize(3)), time() - 1);

    expect(runFileCacheTask($this, 'get'))->toBeNull()
        ->and(file_exists($this->cacheFile))->toBeFalse()
        ->and(runFileCacheTask($this, 'increment'))->toBe(1);
});

it('accepts legacy signatures and rejects altered signatures', function (): void {
    $value = base64_encode(serialize(12));
    $expiresAt = time() + 300;
    $payload = [
        'value' => $value,
        'expires_at' => $expiresAt,
        'mac' => hash_hmac('sha256', "{$value}|{$expiresAt}", $this->appKey),
    ];
    file_put_contents($this->cacheFile, json_encode($payload, JSON_THROW_ON_ERROR));

    expect(runFileCacheTask($this, 'counter'))->toBe(12);
    expect(runFileCacheTask($this, 'increment'))->toBe(13);
    $updated = json_decode(file_get_contents($this->cacheFile), true, flags: JSON_THROW_ON_ERROR);
    expect($updated['mac'])->toBe(hash_hmac('sha256', "{$updated['value']}|{$updated['expires_at']}", Bin2Base64::decode($this->appKey)));

    $updated['value'] = base64_encode(serialize(999));
    file_put_contents($this->cacheFile, json_encode($updated, JSON_THROW_ON_ERROR));

    expect(fn () => runFileCacheTask($this, 'counter'))->toThrow(RuntimeException::class, 'Invalid counter signature.');
    expect(runFileCacheTask($this, 'get'))->toBeNull()
        ->and(file_exists($this->cacheFile))->toBeFalse();
});

it('handles invalid payloads according to the operation', function (): void {
    file_put_contents($this->cacheFile, '{invalid');

    expect(runFileCacheTask($this, 'has'))->toBeNull()
        ->and(file_exists($this->cacheFile))->toBeTrue();
    expect(fn () => runFileCacheTask($this, 'counter'))->toThrow(RuntimeException::class, 'Invalid counter payload.');
    expect(runFileCacheTask($this, 'get'))->toBeNull()
        ->and(file_exists($this->cacheFile))->toBeFalse();

    runFileCacheTask($this, 'set', base64_encode(serialize('not an integer')), time() + 300);
    expect(fn () => runFileCacheTask($this, 'increment'))->toThrow(RuntimeException::class, 'Invalid counter value.');
});

it('returns a cache miss when the directory does not exist', function (): void {
    rmdir($this->cacheDirectory);
    expect(runFileCacheTask($this, 'get'))->toBeNull();
    mkdir($this->cacheDirectory);
});

it('reads entries signed by the previous decoder for unprefixed raw keys', function (): void {
    $this->appKey = str_repeat('A', 32);
    $value = base64_encode(serialize(12));
    $expiresAt = time() + 300;
    $payload = [
        'value' => $value,
        'expires_at' => $expiresAt,
        'mac' => hash_hmac('sha256', "{$value}|{$expiresAt}", Bin2Base64::decode($this->appKey)),
    ];
    file_put_contents($this->cacheFile, json_encode($payload, JSON_THROW_ON_ERROR));

    expect(runFileCacheTask($this, 'counter'))->toBe(12)
        ->and(runFileCacheTask($this, 'increment'))->toBe(13);

    $updated = json_decode(file_get_contents($this->cacheFile), true, flags: JSON_THROW_ON_ERROR);
    expect($updated['mac'])->toBe(hash_hmac('sha256', "{$updated['value']}|{$updated['expires_at']}", $this->appKey));
});
