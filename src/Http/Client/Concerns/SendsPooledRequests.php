<?php

declare(strict_types=1);

namespace Phenix\Http\Client\Concerns;

use Amp\Sync\LocalSemaphore;
use Amp\Sync\Semaphore;
use Closure;
use Phenix\Http\Client\HttpClient;
use Phenix\Http\Client\Pool;
use Phenix\Http\Client\Response;
use Throwable;

use function Amp\async;
use function Amp\Future\await;
use function Amp\Future\awaitAll;

trait SendsPooledRequests
{
    /**
     * @param Closure(Pool): array<array-key, Closure(HttpClient): Response> $closure
     * @param int|null $concurrency
     * @return array<array-key, Response>
     */
    public function pool(Closure $closure, int|null $concurrency = 0): array
    {
        $requests = $closure(new Pool());
        $semaphore = $concurrency !== null && $concurrency > 0 ? new LocalSemaphore($concurrency) : null;
        $futures = [];

        foreach ($requests as $key => $request) {
            $futures[$key] = async(fn (): Response => $this->executePoolRequest($request, $semaphore));
        }

        try {
            return await($futures);
        } catch (Throwable $exception) {
            // Observe sibling failures and let outstanding requests release their slots.
            awaitAll($futures);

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
