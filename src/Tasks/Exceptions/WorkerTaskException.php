<?php

declare(strict_types=1);

namespace Phenix\Tasks\Exceptions;

use Phenix\Exceptions\RuntimeException;
use Throwable;

class WorkerTaskException extends RuntimeException
{
    public readonly string $originalClass;

    /** @param array{exception: string, code: int|string, file: string, line: int} $origin */
    public function __construct(public readonly array $origin, Throwable|null $previous = null)
    {
        $this->originalClass = $origin['exception'];

        parent::__construct("Worker exception: {$this->originalClass}", (int) $origin['code'], $previous);
    }
}
