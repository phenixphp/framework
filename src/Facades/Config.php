<?php

declare(strict_types=1);

namespace Phenix\Facades;

use Phenix\Runtime\Facade;

/**
 * @method static mixed get(string $key, mixed $default = null)
 * @method static void set(string $key, mixed $value)
 * @method static bool has(string $key)
 *
 * @see \Phenix\Runtime\Config
 */
class Config extends Facade
{
    public static function getKeyName(): string
    {
        return \Phenix\Runtime\Config::class;
    }
}
