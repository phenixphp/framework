<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\Route;
use Phenix\Http\Constants\HttpStatus;
use Phenix\Http\Response;
use Tests\Feature\Requests\LargeStreamedRequest;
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

    public function testUrlEncodedFormsCanExceedTheTransportDefaultWithinTheirRouteLimit(): void
    {
        Config::set('app.key', Crypto::generateEncodedKey());
        Config::set('app.url', 'http://127.0.0.1:0');

        Route::post('/large-form', static fn (LargeStreamedRequest $request): Response =>
            response()->json(['size' => strlen($request->input('data'))]));

        $app = $this->app;
        $this->assertNotNull($app);
        $app->run();

        try {
            $client = (new HttpClientBuilder())->build();
            foreach ([true, false] as $withLength) {
                foreach ([131072 => 200, 131073 => 200, 131074 => 413, 100 => 200] as $bytes => $status) {
                    $body = str_repeat('a', $bytes - 5);
                    $content = StreamedContent::fromStream(
                        new ReadableIterableStream(['data=', $body]),
                        $withLength ? $bytes : null,
                        'application/x-www-form-urlencoded'
                    );
                    $request = new Request($this->resolveRequestUri('/large-form'), 'POST', $content);
                    $response = $client->request($request);
                    $data = json_decode($response->getBody()->buffer(), true);

                    $this->assertSame($status, $response->getStatus());
                    if ($status === 200) {
                        $this->assertSame($bytes - 5, $data['size']);
                    }
                }
            }
        } finally {
            $app->stop();
        }
    }
}
