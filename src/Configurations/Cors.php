<?php

declare(strict_types=1);

namespace Phenix\Configurations;

use InvalidArgumentException;
use Phenix\Facades\Config;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;

class Cors extends Configuration
{
    protected array|string $origins;
    protected array $allowedMethods;
    protected int $maxAge;
    protected array $allowedHeaders;
    protected array $exposableHeaders;
    protected bool $allowCredentials;

    public function __construct(array $config)
    {
        $config = [
            ...$config,
            ...[
                'allowed_methods' => [],
                'max_age' => 0,
                'allowed_headers' => [],
                'exposable_headers' => [],
                'allow_credentials' => false,
            ]
        ];

        $this->origins = $this->normalizeOrigins($config['origins'] ?? null);
        $this->allowedMethods = $this->validateTokens('allowed_methods', $config['allowed_methods']);
        $this->allowedHeaders = $this->validateTokens('allowed_headers', $config['allowed_headers']);
        $this->exposableHeaders = $this->validateTokens('exposable_headers', $config['exposable_headers']);

        if (! is_int($config['max_age']) || $config['max_age'] < 0) {
            throw new InvalidArgumentException('CORS max_age must be a non-negative integer.');
        }

        if (! is_bool($config['allow_credentials'])) {
            throw new InvalidArgumentException('CORS allow_credentials must be a boolean.');
        }

        $this->maxAge = $config['max_age'];
        $this->allowCredentials = $config['allow_credentials'];

        if ($this->allowCredentials && in_array('*', $this->origins, true)) {
            throw new InvalidArgumentException('CORS wildcard origin cannot be used when credentials are enabled.');
        }
    }

    public static function build(): self
    {
        $config = Config::get('cors');

        if (! is_array($config)) {
            throw new InvalidArgumentException('CORS configuration must be an array containing origins.');
        }

        return new self($config);
    }

    public function toArray(): array
    {
        return [
            'origins' => (array) $this->origins,
            'allowed_methods' => $this->allowedMethods,
            'max_age' => $this->maxAge,
            'allowed_headers' => $this->allowedHeaders,
            'exposable_headers' => $this->exposableHeaders,
            'allow_credentials' => $this->allowCredentials,
        ];
    }

    /** @return list<string> */
    private function normalizeOrigins(mixed $origins): array
    {
        if (is_string($origins)) {
            $origins = [$origins];
        }

        if (! is_array($origins) || ! array_is_list($origins) || $origins === []) {
            throw new InvalidArgumentException('CORS origins must be a non-empty list of origins or a string.');
        }

        foreach ($origins as $index => $origin) {
            if (! is_string($origin) || ! $this->isValidOrigin($origin)) {
                throw new InvalidArgumentException("Invalid CORS origins[{$index}].");
            }
        }

        return $origins;
    }

    private function isValidOrigin(string $origin): bool
    {
        if ($origin === '*') {
            return true;
        }

        $parts = parse_url($origin);

        if ($parts === false || ! $this->hasValidOriginParts($parts)) {
            return false;
        }

        return filter_var($origin, FILTER_VALIDATE_URL) !== false;
    }

    /** @param array<string, mixed> $parts */
    private function hasValidOriginParts(array $parts): bool
    {
        if (! isset($parts['scheme'], $parts['host']) ||
            ! in_array(strtolower($parts['scheme']), ['http', 'https'], true) ||
            array_key_exists('user', $parts) || array_key_exists('pass', $parts) ||
            array_key_exists('path', $parts) || array_key_exists('query', $parts) ||
            array_key_exists('fragment', $parts)) {
            return false;
        }

        return true;
    }

    /** @return list<string> */
    private function validateTokens(string $key, mixed $values): array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            throw new InvalidArgumentException("CORS {$key} must be a list of HTTP tokens.");
        }

        foreach ($values as $index => $value) {
            if (! is_string($value) || preg_match("/\\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\\z/D", $value) !== 1) {
                throw new InvalidArgumentException("Invalid CORS {$key}[{$index}].");
            }
        }

        return $values;
    }
}
