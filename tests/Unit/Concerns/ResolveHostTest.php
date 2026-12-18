<?php

declare(strict_types=1);

namespace Tests\Unit\Concerns;

use League\Uri\Exceptions\SyntaxError;
use Phenix\App;
use Phenix\Exceptions\RuntimeException;
use Phenix\Runtime\Config;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Concerns\Internal\HostResolver;

class ResolveHostTest extends TestCase
{
    /**
     * @dataProvider validConfiguration
     */
    public function test_resolves_valid_configuration(string $key, mixed $value, string $method, string|int $expected): void
    {
        self::assertSame($expected, $this->resolver($key, $value)->{$method}());
    }

    public static function validConfiguration(): iterable
    {
        yield ['url', 'https://example.test:8443/path', 'resolvePublicHost', 'example.test'];
        yield ['url', 'http://127.0.0.1', 'resolvePublicHost', '127.0.0.1'];
        yield ['url', 'http://[::1]:1337', 'resolvePublicHost', '[::1]'];
        yield ['host', '0.0.0.0', 'resolveBindHost', '0.0.0.0'];
        yield ['host', '127.0.0.1', 'resolveBindHost', '127.0.0.1'];
        yield ['host', 'localhost', 'resolveBindHost', '127.0.0.1'];
        yield ['host', '::', 'resolveBindHost', '::'];
        yield ['host', ' [::1] ', 'resolveBindHost', '::1'];
        yield ['host', '::FFFF:127.0.0.1', 'resolveBindHost', '::FFFF:127.0.0.1'];
        yield ['port', 1, 'resolveBindPort', 1];
        yield ['port', 65535, 'resolveBindPort', 65535];
        yield ['port', ' 00080 ', 'resolveBindPort', 80];
    }

    /**
     * @dataProvider invalidConfiguration
     */
    public function test_rejects_invalid_configuration(string $key, mixed $value, string $method): void
    {
        $resolver = $this->resolver($key, $value);

        $this->expectException(RuntimeException::class);
        $resolver->{$method}();
    }

    public static function invalidConfiguration(): iterable
    {
        foreach (['/path', 'ftp://example.test', 'http://', null, []] as $url) {
            yield ['url', $url, 'resolvePublicHost'];
        }

        foreach (['', '[]', '[::1', '::1]', '[[::1]]', '[127.0.0.1]', 'http://localhost', 'localhost:80', 'a b', '/tmp/socket', '999.0.0.1', 'example.test', true, []] as $host) {
            yield ['host', $host, 'resolveBindHost'];
        }

        foreach ([0, 65536, -1, '80abc', '1e3', '+80', '999999999999999999999', true, null, 80.5, [80]] as $port) {
            yield ['port', $port, 'resolveBindPort'];
        }
    }

    public function test_preserves_the_uri_parser_exception(): void
    {
        try {
            $this->resolver('url', 'http://[bad]')->resolvePublicHost();
            self::fail('Expected an invalid URL exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('App URL must be an absolute HTTP or HTTPS URL with a host.', $exception->getMessage());
            self::assertInstanceOf(SyntaxError::class, $exception->getPrevious());
        }
    }

    private function resolver(string $key, mixed $value): HostResolver
    {
        $app = new App(__DIR__);
        $app->register(Config::class, new Config(['app' => [$key => $value]]));

        return new HostResolver();
    }
}
