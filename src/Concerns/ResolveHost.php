<?php

declare(strict_types=1);

namespace Phenix\Concerns;

use League\Uri\Exceptions\SyntaxError;
use League\Uri\Uri;
use Phenix\Exceptions\RuntimeException;
use Phenix\Facades\Config;

use function in_array;
use function is_int;
use function is_string;

trait ResolveHost
{
    protected function resolvePublicHost(): string
    {
        $url = Config::get('app.url');
        $message = 'App URL must be an absolute HTTP or HTTPS URL with a host.';

        if (! is_string($url)) {
            throw new RuntimeException($message);
        }

        try {
            $uri = Uri::new($url);
        } catch (SyntaxError $exception) {
            throw new RuntimeException($message, previous: $exception);
        }

        $host = $uri->getHost();

        if (! in_array($uri->getScheme(), ['http', 'https'], true) || $host === null || $host === '') {
            throw new RuntimeException($message);
        }

        return $host;
    }

    protected function resolveBindHost(): string
    {
        $host = Config::get('app.host');

        if (! is_string($host)) {
            throw new RuntimeException('Bind host must be an IP address or localhost.');
        }

        $host = trim($host, " \t\n\r\v\f");

        if ($host === '') {
            throw new RuntimeException('Bind host must not be empty.');
        }

        if (strcasecmp($host, 'localhost') === 0) {
            return '127.0.0.1';
        }

        $bracketed = str_starts_with($host, '[') && str_ends_with($host, ']');
        $address = $bracketed ? substr($host, 1, -1) : $host;

        if (filter_var($address, FILTER_VALIDATE_IP, $bracketed ? FILTER_FLAG_IPV6 : 0) === false) {
            throw new RuntimeException('Bind host must be an IP address or localhost.');
        }

        return $address;
    }

    protected function resolveBindPort(): int
    {
        $port = Config::get('app.port');

        if (is_string($port) && preg_match('/\A[0-9]+\z/', trim($port, " \t\n\r\v\f")) === 1) {
            $port = (int) $port;
        }

        if (! is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Bind port must be between 1 and 65535.');
        }

        return $port;
    }
}
