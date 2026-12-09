<?php

declare(strict_types=1);

use Amp\Future;
use Amp\Parallel\Worker\Execution;
use Amp\Parallel\Worker\WorkerPool;
use Phenix\Crypto\Bin2Base64;
use Phenix\Crypto\Cipher;
use Phenix\Crypto\Constants\Bin2Base64Mode;
use Phenix\Crypto\Exceptions\DecryptException;
use Phenix\Crypto\Exceptions\EncryptException;
use Phenix\Crypto\Exceptions\MissingKeyException;
use Phenix\Crypto\Hash as HashService;
use Phenix\Crypto\Tasks\CheckNeedsRehash;
use Phenix\Crypto\Tasks\Decrypt;
use Phenix\Crypto\Tasks\Encrypt;
use Phenix\Crypto\Tasks\GeneratePasswordHash;
use Phenix\Crypto\Tasks\VerifyPasswordHash;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\Hash;
use Phenix\Tasks\Result;

it('generate encoded key successfully', function (): void {
    $key = Crypto::generateEncodedKey();

    expect($key)->toBeString();
})->group('crypto');

it('encrypt and decrypt successfully', function (): void {
    $key = Crypto::generateEncodedKey();

    Config::set('app.key', $key);

    $data = ['foo' => 'bar'];
    $encrypted = Crypto::encrypt($data, true);
    $decrypted = Crypto::decrypt($encrypted, true);

    expect($decrypted)->toBeArray()->and($decrypted)->toEqual($data);
})->group('crypto');

it('encrypt and decrypt string successfully', function (): void {
    $key = Crypto::generateEncodedKey();

    Config::set('app.key', $key);

    $data = 'foo bar';
    $encrypted = Crypto::encryptString($data);
    $decrypted = Crypto::decryptString($encrypted);

    expect($decrypted)->toBeString()->and($decrypted)->toEqual($data);
})->group('crypto');

it('throws exception on failed encryption', function (): void {
    $key = Crypto::generateEncodedKey();

    $key = substr($key, 7);

    Config::set('app.key', $key);

    $data = ['foo' => 'bar'];

    Crypto::encrypt($data, true);
})->throws(EncryptException::class)
->group('crypto');

it('throws exception on failed decryption', function (): void {
    $key = Crypto::generateEncodedKey();

    Config::set('app.key', $key);

    Crypto::decryptString('invalid-encrypted-string');
})->throws(DecryptException::class)
->group('crypto');

it('encrypt and decrypt using cipher', function (): void {
    $key = Crypto::generateEncodedKey();

    $data = ['foo' => 'bar'];

    $cipher = new Cipher($key);
    $encrypted = $cipher->encrypt($data, true);
    $decrypted = $cipher->decrypt($encrypted, true);

    expect($decrypted)->toBeArray()->and($decrypted)->toEqual($data);
})->group('crypto');

it('throws exception when key is missing', function (): void {
    $data = ['foo' => 'bar'];

    Crypto::encrypt($data, true);
})->throws(MissingKeyException::class)
->group('crypto');

it('run encryption and decryption tasks successfully', function (): void {
    $channel = $this->getFakeChannel();
    $cancellation = $this->getFakeCancellation();

    $key = Crypto::generateEncodedKey();

    $data = ['foo' => 'bar'];

    $task = new Encrypt($key, $data);

    $result = $task->run($channel, $cancellation);

    expect($result)->toBeInstanceOf(Result::class);
    expect($result->isSuccess())->toBeTrue();
    expect($result->isFailure())->toBeFalse();
    expect($result->output())->toBeString();
    expect($result->message())->toBeNull();

    $encrypted = $result->output();

    $task = new Decrypt($key, $encrypted);

    $result = $task->run($channel, $cancellation);

    expect($result)->toBeInstanceOf(Result::class);
    expect($result->isSuccess())->toBeTrue();
    expect($result->isFailure())->toBeFalse();
    expect($result->output())->toBeArray();
    expect($result->message())->toBeNull();
    expect($result->output())->toEqual($data);
})->group('crypto');

it('run encryption task with failed result', function (): void {
    $key = Crypto::generateEncodedKey();

    $key = substr($key, 7);

    $data = ['foo' => 'bar'];

    $task = new Encrypt($key, $data);

    $result = $task->run($this->getFakeChannel(), $this->getFakeCancellation());

    expect($result)->toBeInstanceOf(Result::class);
    expect($result->isSuccess())->toBeFalse();
    expect($result->isFailure())->toBeTrue();
    expect($result->output())->toBeNull();
})
->group('crypto');

it('run decryption with failed result', function (): void {
    $key = Crypto::generateEncodedKey();

    $task = new Decrypt($key, 'invalid-encrypted-string');

    $result = $task->run($this->getFakeChannel(), $this->getFakeCancellation());

    expect($result)->toBeInstanceOf(Result::class);
    expect($result->isSuccess())->toBeFalse();
    expect($result->isFailure())->toBeTrue();
    expect($result->output())->toBeNull();
})
->group('crypto');

it('execute hashing operations successfully', function (): void {
    $password = 'password';

    $hash = Hash::make($password);
    $isValid = Hash::verify($hash, $password);
    $needsRehash = Hash::needsRehash($hash);

    expect($hash)->toBeString()
        ->and($isValid)->toBeTrue()
        ->and($needsRehash)->toBeFalse();
})->group('crypto');

it('execute hashing operations successfully using tasks', function (): void {
    $channel = $this->getFakeChannel();
    $cancellation = $this->getFakeCancellation();

    $password = 'password';

    $hashingTask = new GeneratePasswordHash($password);

    $result = $hashingTask->run($channel, $cancellation);

    expect($result->isSuccess())->toBeTrue();

    $hash = $result->output();

    $verificationTask = new VerifyPasswordHash(
        $hash,
        $password
    );

    $result = $verificationTask->run($channel, $cancellation);

    expect($result->isSuccess())->toBeTrue();
    expect($result->output())->toBeTrue();

    $rehashingTask = new CheckNeedsRehash($hash);

    $result = $rehashingTask->run($channel, $cancellation);

    expect($result->isSuccess())->toBeTrue();
    expect($result->output())->toBeFalse();
})
->group('crypto');

it('decrypt data with previous key', function (): void {
    $previousKey = Crypto::generateEncodedKey();
    $newKey = Crypto::generateEncodedKey();

    $data = ['foo' => 'bar'];

    $cipher = new Cipher($previousKey);

    $encrypted = $cipher->encrypt($data, true);

    $task = new Decrypt($newKey, $encrypted, true, $previousKey);

    $result = $task->run($this->getFakeChannel(), $this->getFakeCancellation());

    expect($result)->toBeInstanceOf(Result::class);
    expect($result->isSuccess())->toBeTrue();
    expect($result->output())->toBeArray()->and($result->output())->toEqual($data);
})
->group('crypto');

it('decrypts empty and zero strings', function (): void {
    $cipher = new Cipher(Crypto::generateEncodedKey());

    foreach (['', '0', "binary\0data"] as $value) {
        expect($cipher->decrypt($cipher->encrypt($value, false), false))->toBe($value);
    }
})->group('crypto');

it('decrypts through the facade after key rotation', function (): void {
    $previousKey = Crypto::generateEncodedKey();
    $currentKey = Crypto::generateEncodedKey();
    $encrypted = (new Cipher($previousKey))->encrypt('old', false);

    Config::set('app.key', $currentKey);
    Config::set('app.previous_key', $previousKey);

    expect(Crypto::decryptString($encrypted))->toBe('old');
    $newPayload = Crypto::encryptString('new');
    expect(Crypto::decryptString($newPayload))->toBe('new');
    expect((new Cipher($currentKey))->decrypt($newPayload, false))->toBe('new');
    expect(fn () => (new Cipher($previousKey))->decrypt($newPayload, false))->toThrow(DecryptException::class);
})->group('crypto');

it('rejects truncated ciphertext and invalid keys', function (): void {
    $cipher = new Cipher(Crypto::generateEncodedKey());

    expect(fn () => $cipher->decrypt(base64_encode('short'), false))->toThrow(DecryptException::class);
    expect(fn () => $cipher->decrypt('not valid base64!', false))->toThrow(DecryptException::class);
    expect(fn () => (new Cipher('short'))->encrypt('value', false))->toThrow(EncryptException::class);
    expect(fn () => (new Cipher('unknown:' . str_repeat('a', 40)))->encrypt('value', false))->toThrow(EncryptException::class);
})->group('crypto');

it('uses the current key without requiring a valid previous key', function (): void {
    $key = Crypto::generateEncodedKey();
    $payload = (new Cipher($key))->encrypt('value', false);

    expect((new Cipher($key, 'invalid'))->decrypt($payload, false))->toBe('value');
})->group('crypto');

it('accepts binary keys containing colons and every encoded key format', function (): void {
    $key = ':' . str_repeat('a', 31);

    foreach ([$key, ...array_map(fn (Bin2Base64Mode $mode) => Bin2Base64::encode($key, $mode), Bin2Base64Mode::cases())] as $configuredKey) {
        $cipher = new Cipher($configuredKey);
        expect($cipher->decrypt($cipher->encrypt('value', false), false))->toBe('value');
    }
})->group('crypto');

it('rejects modified ciphertext', function (): void {
    $cipher = new Cipher(Crypto::generateEncodedKey());
    $payload = base64_decode($cipher->encrypt('value', false), true);
    $payload[25] = chr(ord($payload[25]) ^ 1);

    expect(fn () => $cipher->decrypt(base64_encode($payload), false))->toThrow(DecryptException::class);
})->group('crypto');

it('returns false when a password does not match', function (): void {
    $hash = Hash::make('correct');

    expect(Hash::verify($hash, 'incorrect'))->toBeFalse();
})->group('crypto');

it('reports failed hashing tasks', function (string $method, array $arguments, string $message): void {
    $originalPool = \Phenix\App::make(WorkerPool::class);
    $pool = Mockery::mock(WorkerPool::class);
    $pool->shouldReceive('submit')->once()->andReturnUsing(function ($task): Execution {
        return new Execution($task, $this->getFakeChannel(), Future::complete(Result::failure(message: 'secret')));
    });
    $this->app->swap(WorkerPool::class, $pool);

    try {
        expect(fn () => (new HashService())->{$method}(...$arguments))->toThrow(RuntimeException::class, $message);
    } finally {
        $this->app->swap(WorkerPool::class, $originalPool);
    }
})->with([
    ['make', ['password'], 'Password hashing failed.'],
    ['verify', ['hash', 'password'], 'Password verification failed.'],
    ['needsRehash', ['hash'], 'Password rehash check failed.'],
])->group('crypto');
