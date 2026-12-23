<?php

declare(strict_types=1);

namespace Phenix\Session;

use Amp\Http\Server\Session\LocalSessionStorage;
use Amp\Http\Server\Session\RedisSessionStorage;
use Amp\Http\Server\Session\SessionFactory;
use Amp\Http\Server\Session\SessionMiddleware as AmpSessionMiddleware;
use Amp\Http\Server\Session\SessionStorage;
use Phenix\App;
use Phenix\Database\Constants\Connection;
use Phenix\Redis\ClientWrapper;
use Phenix\Session\Constants\Driver;

class SessionMiddlewareFactory
{
    public static function make(string $host): SessionMiddleware
    {
        $config = new SessionConfig();
        $cookie = new Cookie($config, $host);
        $cookieName = $config->cookieName();
        $attributes = $cookie->attributes();

        return new SessionMiddleware(
            new AmpSessionMiddleware(
                factory: new SessionFactory(storage: self::storage($config)),
                cookieAttributes: $attributes,
                cookieName: $cookieName,
            ),
            $cookie,
            $cookieName,
        );
    }

    private static function storage(SessionConfig $config): SessionStorage
    {
        $lifetime = $config->lifetime() * 60;

        if ($config->driver() === Driver::LOCAL) {
            return new LocalSessionStorage(sessionLifetime: $lifetime);
        }

        $connection = Connection::redis($config->connection());

        /** @var ClientWrapper $client */
        $client = App::make($connection);

        return new RedisSessionStorage($client->getClient(), sessionLifetime: $lifetime);
    }
}
