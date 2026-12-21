<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Client;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\File\File as AmpFile;
use Amp\Http\Client\Connection\ConnectionPool;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Phenix\Filesystem\Contracts\File as Filesystem;
use Phenix\Filesystem\File;
use Phenix\Http\Client\HttpClient;
use Phenix\Http\Client\Interceptors\RetryRequests;
use Phenix\Http\Client\StreamResponse;
use Revolt\EventLoop;
use RuntimeException;
use Tests\TestCase;

use function Amp\delay;

class HttpClientLifecycleTest extends TestCase
{
    public function testHeadersAndCredentialsStayWithTheirOwnRequestChain(): void
    {
        $client = new HttpClient();
        $headers = [];
        $client->fake(function (Request $request) use (&$headers): string {
            $headers[] = [$request->getHeader('accept'), $request->getHeader('authorization')];

            return 'ok';
        });

        $pending = $client->withHeaders(['Accept' => 'text/plain', 'Authorization' => 'old']);
        $pending->withBasicAuth('phenix', 'secret')->get('https://phenix.test/basic');
        $client->withToken('token-value', 'Token')->get('https://phenix.test/token');
        $client->get('https://phenix.test/public');

        $this->assertSame([
            ['text/plain', 'Basic ' . base64_encode('phenix:secret')],
            [null, 'Token token-value'],
            [null, null],
        ], $headers);
    }

    public function testRetryReplacesThePreviousPolicyAndCanRestoreTheDefault(): void
    {
        $pool = $this->createMock(ConnectionPool::class);
        $sends = 0;
        $pool->expects($this->exactly(5))->method('getStream')->willReturnCallback(
            static function () use (&$sends): never {
                ++$sends;

                throw new HttpException('Connection failed');
            }
        );

        $client = new class ($pool) extends HttpClient {
            public function __construct(ConnectionPool $pool)
            {
                parent::__construct();
                $this->builder = (new HttpClientBuilder())->usingPool($pool);
            }
        };

        foreach ([2, 0] as $times) {
            try {
                $client->retry(3)->retry($times)->get('https://phenix.test');

                $this->fail('Expected a failed request.');
            } catch (HttpException $exception) {
                $this->assertSame('Connection failed', $exception->getMessage());
                $this->assertSame($times === 2 ? 2 : 5, $sends);
            }
        }
    }

    public function testCancellationDuringRetryDelayPreventsAnotherAttempt(): void
    {
        $delegate = $this->createMock(DelegateHttpClient::class);
        $delegate->expects($this->once())->method('request')->willThrowException(new HttpException('Connection failed'));
        $cancellation = new DeferredCancellation();

        EventLoop::queue($cancellation->cancel(...));

        $this->expectException(CancelledException::class);

        (new RetryRequests(3, 100))->request(
            new Request('https://phenix.test'),
            $cancellation->getCancellation(),
            $delegate
        );
    }

    public function testPoolWaitsForQueuedRequestsBeforePropagatingTheFirstFailure(): void
    {
        $started = new RuntimeException('First request failed');
        $later = new RuntimeException('Queued request failed');
        $ranQueuedRequest = false;
        $client = new HttpClient();

        try {
            $client->pool(static function () use ($started, $later, &$ranQueuedRequest): array {
                return [
                    static fn (): never => throw $started,
                    static function () use ($later, &$ranQueuedRequest): never {
                        delay(0.001);
                        $ranQueuedRequest = true;

                        throw $later;
                    },
                ];
            }, concurrency: 1);
            $this->fail('Expected the pool to propagate the first request failure.');
        } catch (RuntimeException $exception) {
            $this->assertTrue($ranQueuedRequest);
            $this->assertSame($started, $exception);
        }
    }

    public function testDownloadDiscardsTemporaryFileAfterWriteAndCloseFail(): void
    {
        $writeError = new RuntimeException('Write failed');
        $file = $this->createMock(AmpFile::class);
        $file->expects($this->once())->method('write')->willThrowException($writeError);
        $file->expects($this->once())->method('close')->willThrowException(new RuntimeException('Close failed'));

        $filesystem = $this->createMock(File::class);
        $temporaryPath = null;
        $filesystem->expects($this->once())->method('openFile')->willReturnCallback(
            static function (string $path) use ($file, &$temporaryPath): AmpFile {
                $temporaryPath = $path;

                return $file;
            }
        );
        $filesystem->expects($this->never())->method('move');
        $filesystem->expects($this->once())->method('deleteFile')->willReturnCallback(
            function (string $path) use (&$temporaryPath): void {
                $this->assertSame($temporaryPath, $path);
            }
        );
        $this->assertNotNull($this->app);
        $this->app->swap(Filesystem::class, $filesystem);

        $stream = new StreamResponse(new Response(
            '1.1',
            200,
            null,
            [],
            'download',
            new Request('https://phenix.test/file')
        ));

        try {
            $stream->save('existing.txt');
            $this->fail('Expected a failed download.');
        } catch (RuntimeException $exception) {
            $this->assertSame($writeError, $exception);
        }
    }
}
