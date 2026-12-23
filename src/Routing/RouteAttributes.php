<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;

use function is_array;

/** @internal Mutable attributes shared by declarations and their builders. */
class RouteAttributes
{
    public function __construct(
        public string|null $name = null,
        public string $prefix = '',
        public array $middlewares = [],
    ) {
    }

    public function append(array|string|Middleware $middleware): void
    {
        foreach (is_array($middleware) ? $middleware : [$middleware] as $item) {
            $this->middlewares[] = $item;
        }
    }
}
