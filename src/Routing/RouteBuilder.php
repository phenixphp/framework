<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Phenix\Contracts\Arrayable;

class RouteBuilder implements Arrayable
{
    public function __construct(
        private readonly RouteCollection $collection,
        private readonly RouteDefinition $definition,
    ) {
    }

    public function name(string $name): self
    {
        $this->collection->assertMutable();
        $this->definition->attributes->name = $name;

        return $this;
    }

    public function middleware(array|string|Middleware $middleware): self
    {
        $this->collection->assertMutable();
        $this->definition->attributes->append($middleware);

        return $this;
    }

    public function toArray(): array
    {
        return (new RouteCompiler())->compile([$this->definition])->routes[0]->toArray();
    }
}
