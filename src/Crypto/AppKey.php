<?php

declare(strict_types=1);

namespace Phenix\Crypto;

use SensitiveParameter;

use function strlen;

class AppKey
{
    public static function decode(#[SensitiveParameter] string $key): string
    {
        if (strlen($key) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            return $key;
        }

        return Bin2Base64::decode($key);
    }
}
