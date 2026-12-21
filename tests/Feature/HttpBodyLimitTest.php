<?php

declare(strict_types=1);

namespace Tests\Feature;

use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\Route;
use Phenix\Http\Constants\HttpStatus;
use Phenix\Http\Response;
use Tests\Feature\Requests\LimitedStreamedRequest;
use Tests\TestCase;

class HttpBodyLimitTest extends TestCase
{
    public function testServerAppliesTheAggregateLimitAndAcceptsTheNextRequest(): void
    {
        Config::set('app.key', Crypto::generateEncodedKey());

        Route::post('/limited-form', static fn (LimitedStreamedRequest $request): Response =>
            response()->json($request->all()));

        $app = $this->app;

        $this->assertNotNull($app);

        $app->run();

        try {
            $headers = ['Content-Type' => 'application/x-www-form-urlencoded'];

            $this->post('/limited-form', 'a=123456&b=123456', $headers)
                ->assertStatusCode(HttpStatus::PAYLOAD_TOO_LARGE);

            $this->post('/limited-form', 'a=123456&b=12345', $headers)
                ->assertOk()
                ->assertJsonPath('b', '12345');
        } finally {
            $app->stop();
        }
    }
}
