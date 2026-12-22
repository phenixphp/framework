<?php

declare(strict_types=1);

namespace Phenix\Session;

use InvalidArgumentException;
use Phenix\Facades\Config as Configuration;
use Phenix\Session\Constants\Driver;
use Phenix\Session\Constants\SameSite;

use function is_int;
use function is_string;

class SessionConfig
{
    /** @internal Latest expiry representable as a four-digit HTTP cookie date. */
    public const MAX_EXPIRY_TIMESTAMP = 253402300799;

    private array $config;

    public function __construct()
    {
        $this->config = Configuration::get('session', []);
    }

    public function driver(): Driver
    {
        $value = $this->config['driver'] ?? Driver::LOCAL->value;
        $driver = is_string($value) ? Driver::tryFrom($value) : null;

        return $driver ?? throw new InvalidArgumentException('session.driver must be local or redis.');
    }

    public function lifetime(): int
    {
        $lifetime = $this->config['lifetime'] ?? 120;

        if (is_string($lifetime) && ctype_digit($lifetime)) {
            $lifetime = filter_var(ltrim($lifetime, '0'), FILTER_VALIDATE_INT);
        }

        if (! is_int($lifetime) || $lifetime < 1 || $lifetime > intdiv(min(PHP_INT_MAX, self::MAX_EXPIRY_TIMESTAMP - time()), 60)) {
            throw new InvalidArgumentException('session.lifetime must be a positive integer in minutes within the supported range.');
        }

        return $lifetime;
    }

    public function connection(): string
    {
        return $this->config['connection'] ?? 'default';
    }

    public function cookieName(): string
    {
        return $this->config['cookie_name'] ?? 'phenix_session';
    }

    public function path(): string
    {
        return $this->config['path'] ?? '/';
    }

    public function domain(): string|null
    {
        return $this->config['domain'] ?? null;
    }

    public function secure(): bool
    {
        return $this->config['secure'] ?? false;
    }

    public function httpOnly(): bool
    {
        return $this->config['http_only'] ?? true;
    }

    public function sameSite(): SameSite
    {
        $value = $this->config['same_site'] ?? SameSite::LAX->value;
        $sameSite = is_string($value) ? SameSite::tryFrom($value) : null;

        if ($sameSite === null) {
            throw new InvalidArgumentException('session.same_site must be Lax, Strict or None.');
        }

        if ($sameSite === SameSite::NONE && ! $this->secure()) {
            throw new InvalidArgumentException('session.same_site=None requires session.secure=true.');
        }

        return $sameSite;
    }
}
