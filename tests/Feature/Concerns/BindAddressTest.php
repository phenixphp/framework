<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\Route;
use Phenix\Facades\Url;
use Phenix\Http\Request;
use Phenix\Http\Response;
use Tests\TestCase;

class BindAddressTest extends TestCase
{
    /**
     * @dataProvider publicUrls
     */
    public function test_serves_http_over_ipv6_with_the_configured_public_url(string $publicUrl, string $cookieDomain): void
    {
        Config::set('app.key', Crypto::generateEncodedKey());
        Config::set('app.host', '[::1]');
        Config::set('app.url', $publicUrl);
        Config::set('session.domain', null);
        Route::get('/bind-address', function (Request $request): Response {
            $request->session()->put('bind-address', true);

            return response()->json(['ok' => true]);
        });

        $this->app->run();

        try {
            self::assertSame("{$publicUrl}/bind-address", Url::to('/bind-address'));
            $response = $this->get('/bind-address')->assertOk()->assertJsonPath('ok', true);
            $cookie = $response->getHeader('set-cookie');
            self::assertNotNull($cookie);
            self::assertStringContainsString("Domain={$cookieDomain}", $cookie);
        } finally {
            $this->app->stop();
        }
    }

    public static function publicUrls(): iterable
    {
        yield 'separate public hostname' => ['https://public.example.test', 'public.example.test'];
        yield 'IPv6 public host' => ['http://[::1]', '[::1]'];
    }
}
