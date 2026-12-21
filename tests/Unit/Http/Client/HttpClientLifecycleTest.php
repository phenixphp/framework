<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Client;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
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
        $pending->withToken('token-value', 'Token')->get('https://phenix.test/token');
        $pending->get('https://phenix.test/previous');
        $client->get('https://phenix.test/public');

        $this->assertSame([
            ['text/plain', 'Basic ' . base64_encode('phenix:secret')],
            ['text/plain', 'Token token-value'],
            ['text/plain', 'old'],
            [null, null],
        ], $headers);
    }

    public function testClosedFakeBodyCannotBeReadOrSaved(): void
    {
        $client = new HttpClient();
        $client->fake(static fn (): string => 'unread');
        $stream = $client->stream('https://phenix.test/download');
        $this->assertInstanceOf(StreamResponse::class, $stream);

        $stream->close();
        $stream->close();

        $this->assertNull($stream->read());
        $this->expectException(StreamException::class);
        $stream->save(sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)));
    }

    public function testClosingFromProgressPreservesTheDestinationAndRemovesTemporaryFiles(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phenix-download-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $destination = $directory . DIRECTORY_SEPARATOR . 'download';

        try {
            foreach ([5, 11] as $abortAfter) {
                file_put_contents($destination, 'original');
                $stream = new StreamResponse(new Response(
                    '1.1',
                    200,
                    null,
                    [],
                    new ReadableIterableStream(['first', 'second']),
                    new Request('https://phenix.test/download')
                ));

                try {
                    $stream->save($destination, static function (int $bytes, string $chunk, StreamResponse $stream) use ($abortAfter): void {
                        if ($bytes === $abortAfter) {
                            $stream->close();
                        }
                    });
                    $this->fail('Expected the closed download to throw.');
                } catch (StreamException) {
                    $this->assertSame('original', file_get_contents($destination));
                    $this->assertSame(['.', '..', 'download'], scandir($directory));
                }
            }

            $empty = new StreamResponse(new Response('1.1', 200, null, [], '', new Request('https://phenix.test/download')));
            $this->assertSame(0, $empty->save($destination));
            $this->assertSame('', file_get_contents($destination));
        } finally {
            unlink($destination);
            rmdir($directory);
        }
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

    public function testPoolSkipsQueuedWorkWhenAnActiveRequestWaitsForTheCaller(): void
    {
        $failure = new RuntimeException('First failure');
        $signal = new DeferredFuture();
        $finished = new DeferredFuture();
        $queued = new DeferredFuture();
        $client = new HttpClient();
        $watchdog = EventLoop::delay(2, static fn () => $signal->complete());

        try {
            $client->pool(static fn (): array => [
                static fn (): never => throw $failure,
                static function () use ($signal, $finished): never {
                    $signal->getFuture()->await();
                    $finished->complete();

                    throw new RuntimeException('Late failure');
                },
                static function () use ($queued): never {
                    $queued->complete();

                    throw new RuntimeException('Queued request started');
                },
            ], concurrency: 1);
            $this->fail('Expected the first failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertFalse($signal->isComplete());
            $signal->complete();
            $finished->getFuture()->await();
            delay(0);
        } finally {
            EventLoop::cancel($watchdog);
        }

        $this->assertFalse($queued->isComplete());

        $next = new RuntimeException('Independent failure');

        try {
            $client->pool(static fn (): array => [static fn (): never => throw $next], concurrency: 1);
            $this->fail('Expected a fresh pool to run.');
        } catch (RuntimeException $exception) {
            $this->assertSame($next, $exception);
        }
    }

    public function testUnlimitedPoolLetsActiveWorkFinishAfterFailure(): void
    {
        $failure = new RuntimeException('First failure');
        $active = new DeferredFuture();
        $resume = new DeferredFuture();
        $finished = new DeferredFuture();
        $watchdog = EventLoop::delay(2, static fn () => $resume->complete());

        try {
            (new HttpClient())->pool(static fn (): array => [
                static function () use ($active, $resume, $finished): never {
                    $active->complete();
                    $resume->getFuture()->await();
                    $finished->complete();

                    throw new RuntimeException('Late failure');
                },
                static function () use ($active, $failure): never {
                    $active->getFuture()->await();

                    throw $failure;
                },
            ]);
            $this->fail('Expected the first failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertFalse($resume->isComplete());
            $resume->complete();
            $finished->getFuture()->await();
            delay(0);
        } finally {
            EventLoop::cancel($watchdog);
        }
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
