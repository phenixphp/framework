<?php

declare(strict_types=1);

namespace Phenix\Tasks;

use Amp\CancelledException;
use Phenix\Runtime\ErrorHandling\ExceptionContext;
use Phenix\Tasks\Contracts\Result as ContractsResult;
use Phenix\Tasks\Exceptions\WorkerTaskException;
use Throwable;

/** @phpstan-consistent-constructor */
class Result implements ContractsResult
{
    protected bool $status;

    private array|null $exception = null;

    private array $causes = [];

    private bool $cancelled = false;

    protected function __construct(
        protected mixed $output = null,
        protected string|null $message = null,
        bool $status = true
    ) {
        $this->status = $status;
    }

    public function output(): mixed
    {
        return $this->output;
    }

    public function message(): string|null
    {
        return $this->message;
    }

    public function isSuccess(): bool
    {
        return $this->status === true;
    }

    public function isFailure(): bool
    {
        return ! $this->isSuccess();
    }

    public static function success(mixed $output = null, string|null $message = null): static
    {
        return new static($output, $message);
    }

    public static function failure(mixed $output = null, string|null $message = null): static
    {
        return new static($output, $message, false);
    }

    public static function fromException(Throwable $exception, string|null $message = null): static
    {
        $result = static::failure(message: $message ?? $exception->getMessage());
        $result->exception = ExceptionContext::describe($exception);
        $result->causes = ExceptionContext::causes($exception);
        $result->cancelled = $exception instanceof CancelledException;

        return $result;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function exceptionClass(): string|null
    {
        return $this->exception['exception'] ?? null;
    }

    public function exceptionCode(): int|string|null
    {
        return $this->exception['code'] ?? null;
    }

    public function causes(): array
    {
        return $this->causes;
    }

    public function workerException(): WorkerTaskException|null
    {
        if ($this->exception === null) {
            return null;
        }

        $previous = null;

        foreach (array_reverse($this->causes) as $cause) {
            $previous = new WorkerTaskException($cause, $previous);
        }

        return new WorkerTaskException($this->exception, $previous);
    }
}
