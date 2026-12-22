<?php

declare(strict_types=1);

namespace Phenix\Http;

use Amp\Http\HttpStatus;
use Amp\Http\Server\ExceptionHandler as ExceptionHandlerContract;
use Amp\Http\Server\HttpErrorException;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Phenix\Auth\Exceptions\TokenRefreshConflict;
use Throwable;

class ExceptionHandler implements ExceptionHandlerContract
{
    public function __construct(
        private readonly ErrorHandler $errorHandler
    ) {
    }

    public function handleException(Request $request, Throwable $exception): Response
    {
        if ($exception instanceof TokenRefreshConflict) {
            return $this->errorHandler->handleError(
                status: HttpStatus::CONFLICT,
                reason: $exception->getMessage(),
                request: $request
            );
        }

        report($exception, [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'client' => $request->getClient()->getRemoteAddress()->toString(),
        ]);

        if ($exception instanceof HttpErrorException) {
            return $this->errorHandler->handleError(
                status: $exception->getStatus(),
                reason: $exception->getReason(),
                request: $request
            );
        }

        return ! $this->errorHandler->shouldExposeDebugDetails()
            ? $this->errorHandler->handleError(status: HttpStatus::INTERNAL_SERVER_ERROR, request: $request)
            : $this->errorHandler->json(payload: [
                'success' => false,
                'error' => $exception->getMessage(),
                'status' => HttpStatus::INTERNAL_SERVER_ERROR,
                'debug' => [
                    'exception' => $exception::class,
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'path' => $request->getUri()->getPath(),
                ],
            ], status: HttpStatus::INTERNAL_SERVER_ERROR);
    }
}
