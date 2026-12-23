<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Closure;

class RouteGroupBuilder
{
    private readonly RouteAttributes $attributes;

    public function __construct(
        private readonly Router $router,
        private readonly RouteCollection $collection,
    ) {
        $this->attributes = new RouteAttributes();
    }

    public function name(string $name): self
    {
        $this->collection->assertMutable();
        $this->attributes->name = $name;

        return $this;
    }

    public function prefix(string $prefix): self
    {
        $this->collection->assertMutable();
        $this->attributes->prefix = $prefix;

        return $this;
    }

    public function middleware(array|string|Middleware $middleware): self
    {
        $this->collection->assertMutable();
        $this->attributes->append($middleware);

        return $this;
    }

    public function group(Closure $closure): self
    {
        $this->collection->group($this->attributes, fn () => $closure($this->router));

        return $this;
    }
}
