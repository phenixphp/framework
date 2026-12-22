<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amp\ByteStream\StreamException;
use Amp\DeferredFuture;
use Amp\Http\Client\TimeoutException;
use Amp\TimeoutCancellation;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\Http;
use Phenix\Facades\Route;
use Phenix\Http\Client\StreamResponse;
use Phenix\Http\Response;
use Tests\TestCase;

use function Amp\delay;

class HttpStreamingLifecycleTest extends TestCase
{
    public function testClosingClientResponseStopsServerEventProducer(): void
    {
        Config::set('app.key', Crypto::generateEncodedKey());

        $finished = new DeferredFuture();

        Route::get('/live-events', static function () use ($finished): Response {
            return response()->eventStream(static function () use ($finished): iterable {
                try {
                    yield 'data: first';

                    for ($index = 0; $index < 200; ++$index) {
                        delay(0.01);

                        yield 'data: next';
                    }
                } finally {
                    $finished->complete();
                }
            });
        })->name('events.live');

        $app = $this->app;

        $this->assertNotNull($app);

        $app->run();

        try {
            $response = Http::stream(route('events.live'));

            $this->assertInstanceOf(StreamResponse::class, $response);

            try {
                $this->assertStringStartsWith("data: first\n\n", $response->read() ?? '');
            } finally {
                $response->close();
            }

            $finished->getFuture()->await(new TimeoutCancellation(1));
        } finally {
            $app->stop();
        }
    }

    public function testDownloadTransferTimeoutIsReportedDuringBodyRead(): void
    {
        Config::set('app.key', Crypto::generateEncodedKey());

        Route::get('/slow-download', static fn (): Response => response()->eventStream(
            static function (): iterable {
                yield 'data: first';
                delay(0.5);

                yield 'data: late';
            }
        ))->name('download.slow');

        $app = $this->app;

        $this->assertNotNull($app);

        $app->run();

        try {
            $response = Http::stream(route('download.slow'), transferTimeout: 0.25);

            $this->assertInstanceOf(StreamResponse::class, $response);

            try {
                $this->assertStringStartsWith("data: first\n\n", $response->read() ?? '');

                $response->read();

                $this->fail('Expected the transfer timeout to interrupt the read.');
            } catch (StreamException $exception) {
                $this->assertInstanceOf(TimeoutException::class, $exception->getPrevious());
            } finally {
                $response->close();
            }
        } finally {
            $app->stop();
        }
    }
}
