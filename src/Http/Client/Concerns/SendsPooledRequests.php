<?php

declare(strict_types=1);

namespace Phenix\Http\Client\Concerns;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Sync\LocalSemaphore;
use Amp\Sync\Semaphore;
use Closure;
use Phenix\Http\Client\HttpClient;
use Phenix\Http\Client\Pool;
use Phenix\Http\Client\Response;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;
use function Amp\Future\await;
use function Amp\Future\awaitAll;

trait SendsPooledRequests
{
    private const POOL_FAILURE_GRACE_SECONDS = 0.1;

    /**
     * @param Closure(Pool): array<array-key, Closure(HttpClient): Response> $closure
     * @param int|null $concurrency
     * @return array<array-key, Response>
     */
    public function pool(Closure $closure, int|null $concurrency = 0): array
    {
        $requests = $closure(new Pool());
        $semaphore = $concurrency !== null && $concurrency > 0 ? new LocalSemaphore($concurrency) : null;
        $deadline = new DeferredCancellation();
        $cancellation = $deadline->getCancellation();
        $futures = [];

        foreach ($requests as $key => $request) {
            // Check after acquiring a slot, immediately before invoking the caller's code.
            $guarded = static function (HttpClient $client) use ($request, $cancellation): Response {
                $cancellation->throwIfRequested();

                return $request($client);
            };

            $futures[$key] = async(fn (): Response => $this->executePoolRequest($guarded, $semaphore));
        }

        try {
            return await($futures);
        } catch (Throwable $exception) {
            // Keep the timer referenced even when a sibling only awaits the caller.
            $timer = EventLoop::delay(self::POOL_FAILURE_GRACE_SECONDS, static fn () => $deadline->cancel());

            try {
                awaitAll($futures, $cancellation);
            } catch (CancelledException) {
                foreach ($futures as $future) {
                    $future->ignore();
                }
            } finally {
                EventLoop::cancel($timer);
            }

            throw $exception;
        }
    }

    /**
     * @param Closure(HttpClient): Response $request
     */
    protected function executePoolRequest(Closure $request, Semaphore|null $semaphore): Response
    {
        if ($semaphore === null) {
            return $request($this);
        }

        $lock = $semaphore->acquire();

        try {
            return $request($this);
        } finally {
            $lock->release();
        }
    }
}
