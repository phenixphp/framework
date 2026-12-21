<?php

declare(strict_types=1);

namespace Phenix\Crypto;

use InvalidArgumentException;
use Phenix\Crypto\Contracts\Cipher as CipherContract;
use Phenix\Crypto\Exceptions\DecryptException;
use Phenix\Crypto\Exceptions\EncryptException;
use SensitiveParameter;
use SodiumException;

use function strlen;

class Cipher implements CipherContract
{
    public function __construct(
        #[SensitiveParameter]
        protected string $key,
        #[SensitiveParameter]
        protected string|null $previousKey = null,
    ) {
    }

    public function encrypt(#[SensitiveParameter] object|array|string $value, bool $serialize = true): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        try {
            $key = $this->parseKey($this->key);
        } catch (InvalidArgumentException|SodiumException $exception) {
            throw new EncryptException('Invalid encryption key.', previous: $exception);
        }

        $output = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            message: $serialize ? serialize($value) : $value,
            additional_data: '',
            nonce: $nonce,
            key: $key
        );

        if (! $output) {
            throw new EncryptException();
        }

        return sodium_bin2base64("{$nonce}{$output}", SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    public function decrypt(#[SensitiveParameter] string $payload, bool $unserialize = true): object|array|string
    {
        try {
            $payload = sodium_base642bin($payload, SODIUM_BASE64_VARIANT_ORIGINAL);
        } catch (SodiumException $exception) {
            throw new DecryptException('Invalid encrypted data.', previous: $exception);
        }

        if (strlen($payload) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new DecryptException('Invalid encrypted data.');
        }

        $nonce = substr($payload, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipherText = substr($payload, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        $decrypted = false;

        foreach ([$this->key, $this->previousKey] as $configuredKey) {
            if ($configuredKey === null) {
                continue;
            }

            try {
                $key = $this->parseKey($configuredKey);
            } catch (InvalidArgumentException|SodiumException $exception) {
                throw new DecryptException('Invalid decryption key.', previous: $exception);
            }

            $decrypted = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $cipherText,
                '',
                $nonce,
                $key
            );

            if ($decrypted !== false) {
                break;
            }
        }

        if ($decrypted === false) {
            throw new DecryptException('Could not decrypt the data.');
        }

        return $unserialize ? unserialize($decrypted) : $decrypted;
    }

    protected function parseKey(#[SensitiveParameter] string $key): string
    {
        if (strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES && str_contains($key, ':')) {
            $key = Bin2Base64::decode($key);
        }

        if (strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new InvalidArgumentException('Invalid key length.');
        }

        return $key;
    }
}
