<?php

declare(strict_types=1);

namespace Tests\Unit\Routing\Internal;

use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Closure;

class RecordingMiddleware implements Middleware
{
    public function __construct(private string $name, private Closure $record)
    {
    }

    public function handleRequest(Request $request, RequestHandler $next): Response
    {
        ($this->record)("+{$this->name}");

        try {
            if ($this->name === 'stop') {
                return new Response(403);
            }

            return $next->handleRequest($request);
        } finally {
            ($this->record)("-{$this->name}");
        }
    }
}
