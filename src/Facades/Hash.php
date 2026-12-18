<?php

declare(strict_types=1);

namespace Phenix\Facades;

use Phenix\Crypto\Contracts\Hasher;
use Phenix\Runtime\Facade;

/**
 * @method static string make(string $password)
 * @method static bool verify(string $hash, string $password)
 * @method static bool needsRehash(string $hash)
 *
 * @see \Phenix\Crypto\Hash
 */
class Hash extends Facade
{
    public static function getKeyName(): string
    {
        return Hasher::class;
    }
}
