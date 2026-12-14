<?php

declare(strict_types=1);

namespace Tests\Unit\Configurations;

use InvalidArgumentException;
use Phenix\Configurations\Cors;
use PHPUnit\Framework\TestCase;

class CorsTest extends TestCase
{
    public function test_partial_configuration_has_conservative_defaults(): void
    {
        $config = new Cors(['origins' => 'https://example.com']);

        self::assertSame([
            'origins' => ['https://example.com'],
            'allowed_methods' => [],
            'max_age' => 0,
            'allowed_headers' => [],
            'exposable_headers' => [],
            'allow_credentials' => false,
        ], $config->toArray());
    }

    public function test_explicit_values_are_preserved(): void
    {
        $values = [
            'origins' => ['http://localhost:5173', 'https://[::1]:443'],
            'allowed_methods' => ['GET', 'POST'],
            'max_age' => 0,
            'allowed_headers' => ['Content-Type'],
            'exposable_headers' => ['X-Request-Id'],
            'allow_credentials' => true,
        ];

        self::assertSame($values, (new Cors($values))->toArray());
    }

    public function test_environment_value_in_fixture_has_precedence(): void
    {
        $previous = $_ENV['CORS_ORIGIN'] ?? null;

        try {
            unset($_ENV['CORS_ORIGIN']);
            $defaults = require __DIR__ . '/../../fixtures/application/config/cors.php';
            self::assertSame(['*'], (new Cors($defaults))->toArray()['origins']);

            $_ENV['CORS_ORIGIN'] = 'https://frontend.example';
            $configured = require __DIR__ . '/../../fixtures/application/config/cors.php';
            self::assertSame(['https://frontend.example'], (new Cors($configured))->toArray()['origins']);

            $_ENV['CORS_ORIGIN'] = '';
            $invalid = require __DIR__ . '/../../fixtures/application/config/cors.php';
            $this->expectException(InvalidArgumentException::class);
            new Cors($invalid);
        } finally {
            if ($previous === null) {
                unset($_ENV['CORS_ORIGIN']);
            } else {
                $_ENV['CORS_ORIGIN'] = $previous;
            }
        }
    }

    /**
     * @dataProvider invalidConfigurations
     */
    public function test_invalid_configuration_identifies_its_key(array $values, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);

        new Cors($values);
    }

    public static function invalidConfigurations(): array
    {
        return [
            'missing origin' => [[], 'origins'],
            'empty origin' => [['origins' => ''], 'origins'],
            'empty list' => [['origins' => []], 'origins'],
            'nested origin' => [['origins' => [[]]], 'origins'],
            'url path' => [['origins' => 'https://example.com/path'], 'origins'],
            'bad port' => [['origins' => 'https://example.com:99999'], 'origins'],
            'origin false' => [['origins' => false], 'origins'],
            'origin zero' => [['origins' => '0'], 'origins'],
            'origin credentials' => [['origins' => 'https://user@example.com'], 'origins'],
            'origin query' => [['origins' => 'https://example.com?x=1'], 'origins'],
            'origin fragment' => [['origins' => 'https://example.com#fragment'], 'origins'],
            'nested header' => [['origins' => '*', 'allowed_headers' => [[]]], 'allowed_headers'],
            'header control' => [['origins' => '*', 'exposable_headers' => ["X-Test\nBad"]], 'exposable_headers'],
            'bad method' => [['origins' => '*', 'allowed_methods' => ['GET POST']], 'allowed_methods'],
            'negative age' => [['origins' => '*', 'max_age' => -1], 'max_age'],
            'string age' => [['origins' => '*', 'max_age' => '0'], 'max_age'],
            'null age' => [['origins' => '*', 'max_age' => null], 'max_age'],
            'string credentials' => [['origins' => '*', 'allow_credentials' => 'false'], 'allow_credentials'],
            'wildcard credentials' => [['origins' => '*', 'allow_credentials' => true], 'credentials'],
            'mixed wildcard credentials' => [['origins' => ['*', 'https://example.com'], 'allow_credentials' => true], 'credentials'],
        ];
    }
}
