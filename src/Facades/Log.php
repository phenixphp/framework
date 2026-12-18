<?php

declare(strict_types=1);

namespace Phenix\Facades;

use Mockery\Expectation;
use Mockery\ExpectationInterface;
use Mockery\HigherOrderMessage;
use Phenix\Runtime\Facade;
use Phenix\Testing\Mockery;

/**
 * @method static void info(string|\Stringable $message, array $context = [])
 * @method static void warning(string|\Stringable $message, array $context = [])
 * @method static void error(string|\Stringable $message, array $context = [])
 * @method static void debug(string|\Stringable $message, array $context = [])
 * @method static void notice(string|\Stringable $message, array $context = [])
 * @method static void critical(string|\Stringable $message, array $context = [])
 * @method static void alert(string|\Stringable $message, array $context = [])
 * @method static void emergency(string|\Stringable $message, array $context = [])
 *
 * @see \Phenix\Runtime\Log
 */
class Log extends Facade
{
    public static function getKeyName(): string
    {
        return \Phenix\Runtime\Log::class;
    }

    public static function shouldReceive(string $method): Expectation|ExpectationInterface|HigherOrderMessage
    {
        $mock = Mockery::forFacade(self::getKeyName(), partial: true);

        return $mock->shouldReceive($method);
    }
}
