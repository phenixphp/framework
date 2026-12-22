<?php

declare(strict_types=1);

namespace Phenix\Session;

use Amp\Http\Cookie\CookieAttributes;
use DateTimeImmutable;
use Phenix\Util\Date;

class Cookie
{
    public function __construct(
        private SessionConfig $config,
        private string $host
    ) {
    }

    public function build(): CookieAttributes
    {
        return $this->attributes()->withExpiry($this->expiry());
    }

    public function expiry(): DateTimeImmutable
    {
        $now = Date::now()->toDateTimeImmutable();
        $timestamp = $now->getTimestamp();
        // HTTP cookie dates use a four-digit year.
        $duration = min($this->config->lifetime() * 60, SessionConfig::MAX_EXPIRY_TIMESTAMP - $timestamp);

        return $now->setTimestamp($timestamp + $duration);
    }

    public function attributes(): CookieAttributes
    {
        $cookieAttributes = CookieAttributes::default()
            ->withDomain($this->config->domain() ?? $this->host)
            ->withSameSite($this->config->sameSite()->value)
            ->withPath($this->config->path());

        if (! $this->config->httpOnly()) {
            $cookieAttributes = $cookieAttributes->withoutHttpOnly();
        }

        if ($this->config->secure()) {
            $cookieAttributes = $cookieAttributes->withSecure();
        }

        return $cookieAttributes;
    }
}
