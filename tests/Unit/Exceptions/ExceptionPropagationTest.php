<?php

declare(strict_types=1);

namespace Tests\Unit\Exceptions;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\HttpErrorException;
use Amp\Http\Server\Request;
use Amp\Parallel\Worker\Execution;
use Amp\Parallel\Worker\WorkerPool;
use Amp\Socket\InternetAddress;
use Closure;
use InvalidArgumentException;
use League\Uri\Http;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Phenix\App;
use Phenix\Auth\Exceptions\TokenRefreshConflict;
use Phenix\Crypto\Cipher;
use Phenix\Crypto\Crypto;
use Phenix\Crypto\Exceptions\DecryptException;
use Phenix\Crypto\Exceptions\EncryptException;
use Phenix\Crypto\Hash;
use Phenix\Exceptions\RuntimeException;
use Phenix\Facades\Config;
use Phenix\Http\ErrorHandler;
use Phenix\Http\ExceptionHandler;
use Phenix\Runtime\Log;
use Phenix\Tasks\Exceptions\WorkerTaskException;
use Phenix\Tasks\Result;
use SodiumException;
use Tests\TestCase;
use Tests\Unit\Exceptions\Internal\FailingTask;
use Tests\Unit\Tasks\Internal\DelayableTask;
use Throwable;

use function Amp\ByteStream\buffer;

class ExceptionPropagationTest extends TestCase
{
    /** @dataProvider errors */
    public function test_logger_failure_preserves_http_response(Throwable $error, bool $debug, int $status, string $message): void
    {
        Config::set('app.debug', $debug);

        $log = $this->createMock(Log::class);
        $log->expects($status === 409 ? self::never() : self::once())->method('error')->willThrowException(new LogicException('broken logger'));
        $this->app->swap(Log::class, $log);
        $client = $this->createStub(Client::class);
        $client->method('getRemoteAddress')->willReturn(new InternetAddress('127.0.0.1', 8080));
        $request = new Request($client, 'GET', Http::new('http://localhost/test'));
        $contents = $this->captureErrorLog(function () use ($request, $error, $status, $message, $debug): void {
            $response = (new ExceptionHandler(new ErrorHandler()))->handleException($request, $error);

            $this->assertSame($status, $response->getStatus());

            $data = json_decode(buffer($response->getBody()), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame($message, $data['error']);
            $this->assertSame($debug, isset($data['debug']));
        });

        if ($status === 409) {
            $this->assertSame('', $contents);

            return;
        }

        $this->assertStringContainsString('Failed to report ' . $error::class, $contents);
    }

    public static function errors(): iterable
    {
        yield [new HttpErrorException(404), false, 404, 'Not Found'];
        yield [new RuntimeException('private'), false, 500, 'Internal Server Error'];
        yield [new RuntimeException('private'), true, 500, 'private'];
        yield [new TokenRefreshConflict('conflict'), false, 409, 'conflict'];
    }

    public function test_report_falls_back_to_php_error_log_when_logger_throws(): void
    {
        $log = $this->createMock(Log::class);
        $log->expects(self::once())->method('error')->willThrowException(new LogicException('broken logger'));
        $this->app->swap(Log::class, $log);
        $contents = $this->captureErrorLog(static function (): void {
            report(new RuntimeException('private error'));
        });

        $this->assertStringContainsString('Failed to report ' . RuntimeException::class, $contents);
        $this->assertStringNotContainsString('private error', $contents);
        $this->assertStringNotContainsString('broken logger', $contents);
    }

    public function test_report_limits_causes_and_omits_their_messages(): void
    {
        $records = new TestHandler();
        $this->app->swap(Log::class, new Log(new Logger('test', [$records])));
        $error = new LogicException('secret', 1);
        report($error);

        for ($code = 2; $code <= 10; ++$code) {
            $error = new RuntimeException('wrapper', $code, $error);
        }

        report($error, ['request_id' => 3]);
        [$first, $last] = $records->getRecords();
        $this->assertSame([], $first->context['previous']);
        $this->assertSame(10, $last->context['code']);
        $this->assertSame(3, $last->context['request_id']);
        $this->assertSame([9, 8, 7, 6, 5], array_column($last->context['previous'], 'code'));
        $this->assertSame(['exception', 'code', 'file', 'line'], array_keys($last->context['previous'][0]));
    }

    public function test_report_omits_arguments_even_when_php_captures_them(): void
    {
        $records = new TestHandler();
        $this->app->swap(Log::class, new Log(new Logger('test', [$records])));
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $factory = static fn (string $password): RuntimeException => new RuntimeException('safe', 0, new LogicException('private cause'));
            report($factory('secret-argument'));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        $context = $records->getRecords()[0]->context;

        $this->assertSame(LogicException::class, $context['previous'][0]['exception']);
        $this->assertStringNotContainsString('private cause', serialize($context));
        $this->assertStringNotContainsString('secret-argument', serialize($context));
    }

    public function test_explicit_cancellation_preserves_the_reason_class(): void
    {
        $source = new DeferredCancellation();
        $source->cancel(new LogicException('private reason'));
        $result = (new FailingTask())->run($this->getFakeChannel(), $source->getCancellation());

        $this->assertTrue($result->isCancelled());
        $this->assertSame(LogicException::class, $result->causes()[0]['exception']);
    }

    public function test_hashing_retains_safe_remote_diagnostics(): void
    {
        $originalPool = App::make(WorkerPool::class);
        $pool = $this->createStub(WorkerPool::class);
        $pool->method('submit')->willReturnCallback(function ($task): Execution {
            $failure = Result::fromException(new LogicException('private reason', 47));

            return new Execution($task, $this->getFakeChannel(), Future::complete($failure));
        });

        $this->app->swap(WorkerPool::class, $pool);

        try {
            (new Hash())->make('password');
            self::fail('Expected hashing failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Password hashing failed.', $error->getMessage());
            $this->assertInstanceOf(WorkerTaskException::class, $error->getPrevious());
            $this->assertSame(47, $error->getPrevious()->getCode());
            $this->assertStringNotContainsString('private reason', $error->getPrevious()->getMessage());
        } finally {
            $this->app->swap(WorkerPool::class, $originalPool);
        }
    }

    public function test_worker_preserves_safe_failure_metadata(): void
    {
        $result = (new FailingTask())->output();

        $this->assertSame('Worker failed', $result->message());
        $this->assertFalse($result->isCancelled());
        $this->assertSame(RuntimeException::class, $result->exceptionClass());
        $this->assertSame(41, $result->exceptionCode());
        $this->assertSame(LogicException::class, $result->causes()[0]['exception']);
        $this->assertSame(12, $result->causes()[0]['code']);
        $this->assertStringNotContainsString('private cause', serialize($result));
    }

    public function test_timeout_is_distinct_from_a_manual_failure(): void
    {
        $task = new DelayableTask(3);
        $task->setTimeout(1);
        $result = $task->output();

        $this->assertTrue($result->isCancelled());
        $this->assertTrue($result->isFailure());
        $this->assertSame(CancelledException::class, $result->exceptionClass());

        $manual = Result::failure('output', $result->message());

        $this->assertSame('output', $manual->output());
        $this->assertFalse($manual->isCancelled());
        $this->assertNull($manual->exceptionClass());
        $this->assertNull($manual->exceptionCode());
        $this->assertSame([], $manual->causes());
    }

    public function test_cipher_chains_invalid_keys_without_disclosing_the_prefix(): void
    {
        $cipher = new Cipher('secret-prefix:abc');

        try {
            $cipher->encrypt('test');

            self::fail('Expected invalid encryption key.');
        } catch (EncryptException $error) {
            $this->assertInstanceOf(InvalidArgumentException::class, $error->getPrevious());
            $this->assertStringNotContainsString('secret-prefix', $error->getPrevious()->getMessage());
        }

        $payload = (new Cipher(random_bytes(32)))->encrypt('test');

        try {
            $cipher->decrypt($payload);

            self::fail('Expected invalid decryption key.');
        } catch (DecryptException $error) {
            $this->assertInstanceOf(InvalidArgumentException::class, $error->getPrevious());
        }
    }

    public function test_malformed_payload_preserves_local_and_remote_causes(): void
    {
        $key = random_bytes(32);

        try {
            (new Cipher($key))->decrypt('!');

            self::fail('Expected malformed payload.');
        } catch (DecryptException $error) {
            $this->assertInstanceOf(SodiumException::class, $error->getPrevious());
        }

        try {
            (new Crypto($key))->decrypt('!');

            self::fail('Expected malformed payload.');
        } catch (DecryptException $error) {
            $remote = $error->getPrevious();
            $this->assertInstanceOf(WorkerTaskException::class, $remote);
            $this->assertSame(DecryptException::class, $remote->originalClass);
            $this->assertSame(SodiumException::class, $remote->getPrevious()->originalClass);
        }
    }

    private function captureErrorLog(Closure $callback): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phenix-report-');

        $this->assertIsString($path);
        $previous = ini_set('error_log', $path);

        try {
            $this->assertIsString($previous);
            $callback();

            $contents = file_get_contents($path);
            $this->assertIsString($contents);

            return $contents;
        } finally {
            if ($previous !== false) {
                ini_set('error_log', $previous);
            }

            unlink($path);
        }
    }
}
