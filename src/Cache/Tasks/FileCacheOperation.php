<?php

declare(strict_types=1);

namespace Phenix\Cache\Tasks;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use FilesystemIterator;
use InvalidArgumentException;
use Phenix\Crypto\AppKey;
use Phenix\Crypto\Bin2Base64;
use Phenix\Exceptions\RuntimeException;
use Phenix\Tasks\Result;
use SensitiveParameter;
use SodiumException;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function strlen;

/** @implements Task<Result, mixed, mixed> */
class FileCacheOperation implements Task
{
    public function __construct(
        private string $path,
        private string $operation,
        #[SensitiveParameter]
        private string $key,
        private string|null $filename = null,
        private string|null $value = null,
        private int|null $expiresAt = null,
        private int $ttl = 0,
        #[SensitiveParameter]
        private string|null $previousKey = null,
    ) {
    }

    public function run(Channel $channel, Cancellation $cancellation): Result
    {
        $cancellation->throwIfRequested();
        clearstatcache(true, $this->path);

        if (in_array($this->operation, ['get', 'has', 'counter', 'delete'], true) && ! is_dir($this->path)) {
            return Result::success();
        }

        $directory = $this->lock($this->path . DIRECTORY_SEPARATOR . '.cache.lock', $this->filename === null ? LOCK_EX : LOCK_SH);

        try {
            if ($this->filename === null) {
                $this->clear();

                return Result::success();
            }

            // Bound the number of persistent locks, even for an unbounded set of client IPs.
            $bucket = substr(basename($this->filename), 0, 2);
            $entry = $this->lock($this->path . DIRECTORY_SEPARATOR . ".cache-{$bucket}.lock", LOCK_EX);

            try {
                return Result::success($this->runEntryOperation($this->filename));
            } finally {
                fclose($entry);
            }
        } finally {
            fclose($directory);
        }
    }

    /** @return resource */
    private function lock(string $path, int $mode)
    {
        $handle = fopen($path, 'c');

        if ($handle === false) {
            throw new RuntimeException("Unable to open cache lock {$path}.");
        }

        if (! flock($handle, $mode)) {
            fclose($handle);

            throw new RuntimeException("Unable to acquire cache lock {$path}.");
        }

        return $handle;
    }

    private function runEntryOperation(string $filename): string|int|null
    {
        // Both reads and mutations bypass Amp's process-local filesystem status cache.
        clearstatcache(true, $filename);

        if ($this->operation === 'delete') {
            $this->delete($filename);

            return null;
        }

        if ($this->operation === 'set') {
            $this->write($filename, (string) $this->value, $this->expiresAt);

            return null;
        }

        return $this->readEntryOperation($filename);
    }

    private function readEntryOperation(string $filename): string|int|null
    {
        $counter = $this->operation === 'counter' || $this->operation === 'increment';
        $value = $this->read($filename, $counter);

        if ($this->operation === 'fill' && $value === null) {
            $value = (string) $this->value;

            $this->write($filename, $value, $this->expiresAt);
        }

        if (! $counter) {
            return $value;
        }

        $count = $value === null ? 0 : unserialize(base64_decode($value), ['allowed_classes' => false]);

        if (! is_int($count)) {
            throw new RuntimeException('Invalid counter value.');
        }

        if ($this->operation === 'increment') {
            $count++;

            $this->write($filename, base64_encode(serialize($count)), time() + $this->ttl);
        }

        return $count;
    }

    private function read(string $filename, bool $counter): string|null
    {
        if (! is_file($filename)) {
            return null;
        }

        $raw = file_get_contents($filename);

        if ($raw === false) {
            throw new RuntimeException('Unable to read cache entry.');
        }

        return $this->readPayload($filename, $raw, $counter);
    }

    private function readPayload(string $filename, string $raw, bool $counter): string|null
    {
        $data = json_decode($raw, true);

        if ($this->isInvalidPayload($data)) {
            return $this->invalid($filename, $counter, 'Invalid counter payload.');
        }

        $expiresAt = $data['expires_at'];

        $validMac = $this->validMac($data['value'], $expiresAt, $data['mac'], $this->key);

        if (! $validMac && $counter && ! empty($this->previousKey) && AppKey::decode($this->previousKey) !== '') {
            $validMac = $this->validMac($data['value'], $expiresAt, $data['mac'], $this->previousKey);
        }

        if (! $validMac) {
            return $this->invalid($filename, $counter, 'Invalid counter signature.');
        }

        if ($expiresAt !== null && $expiresAt <= time()) {
            $this->delete($filename);
            $data['value'] = null;
        }

        return $data['value'];
    }

    private function validMac(string $value, int|null $expiresAt, string $mac, #[SensitiveParameter] string $key): bool
    {
        $message = "{$value}|" . ($expiresAt ?? 'forever');
        $valid = hash_equals(hash_hmac('sha256', $message, AppKey::decode($key)), $mac);

        if (! $valid) {
            // Entries written by older versions used the encoded application key.
            $valid = hash_equals(hash_hmac('sha256', $message, $key), $mac);
        }

        if (! $valid && strlen($key) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            try {
                // A previous version decoded unprefixed 32-byte keys before signing.
                $legacyKey = Bin2Base64::decode($key);
                $valid = hash_equals(hash_hmac('sha256', $message, $legacyKey), $mac);
            } catch (InvalidArgumentException|SodiumException) {
                // Raw keys do not need to be valid Base64.
            }
        }

        return $valid;
    }

    private function isInvalidPayload(mixed $data): bool
    {
        return ! is_array($data) || ! isset($data['value'], $data['mac']) || ! array_key_exists('expires_at', $data)
            || ! is_string($data['value']) || ! is_string($data['mac'])
            || ($data['expires_at'] !== null && ! is_int($data['expires_at']));
    }

    private function invalid(string $filename, bool $counter, string $message): null
    {
        if ($counter) {
            throw new RuntimeException($message);
        }

        if ($this->operation !== 'has') {
            $this->delete($filename);
        }

        return null;
    }

    private function write(string $filename, string $value, int|null $expiresAt): void
    {
        $payload = json_encode([
            'expires_at' => $expiresAt,
            'value' => $value,
            'mac' => $this->mac($value, $expiresAt),
        ], JSON_THROW_ON_ERROR);
        $temporary = tempnam($this->path, '.cache-');

        if ($temporary === false) {
            throw new RuntimeException('Unable to create temporary cache entry.');
        }

        try {
            if (file_put_contents($temporary, $payload) !== strlen($payload) || ! rename($temporary, $filename)) {
                throw new RuntimeException('Unable to write cache entry.');
            }
        } finally {
            $this->delete($temporary);
        }
    }

    private function mac(string $value, int|null $expiresAt): string
    {
        return hash_hmac('sha256', "{$value}|" . ($expiresAt ?? 'forever'), AppKey::decode($this->key));
    }

    private function delete(string $filename): void
    {
        if (is_file($filename) && ! unlink($filename)) {
            throw new RuntimeException("Unable to delete cache entry {$filename}.");
        }
    }

    private function clear(): void
    {
        $files = new FilesystemIterator($this->path);

        foreach ($files as $file) {
            if ($file->getExtension() === 'cache') {
                $filename = $file->getPathname();
                clearstatcache(true, $filename);
                $this->delete($filename);
            }
        }
    }
}
