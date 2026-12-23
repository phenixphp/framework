<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Closure;
use Phenix\Contracts\Arrayable;
use Phenix\Http\Constants\HttpMethod;
use Phenix\Routing\Exceptions\RouteNotFoundException;

class Router implements Arrayable
{
    private readonly RouteCollection $collection;

    public function __construct(string $baseName = '', string $prefix = '', array $middleware = [])
    {
        $this->collection = new RouteCollection(new RouteAttributes($baseName, $prefix, $middleware));
    }

    /**
     * @param Closure|array<int, string> $handler
     */
    public function get(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->collection->add(HttpMethod::GET, $path, $handler);
    }

    public function post(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->collection->add(HttpMethod::POST, $path, $handler);
    }

    public function put(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->collection->add(HttpMethod::PUT, $path, $handler);
    }

    public function patch(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->collection->add(HttpMethod::PATCH, $path, $handler);
    }

    public function delete(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->collection->add(HttpMethod::DELETE, $path, $handler);
    }

    public function group(Closure $closure): RouteGroupBuilder
    {
        return (new RouteGroupBuilder($this, $this->collection))->group($closure);
    }

    public function name(string $name): RouteGroupBuilder
    {
        return (new RouteGroupBuilder($this, $this->collection))->name($name);
    }

    public function prefix(string $prefix): RouteGroupBuilder
    {
        return (new RouteGroupBuilder($this, $this->collection))->prefix($prefix);
    }

    public function middleware(array|string|Middleware $middleware): RouteGroupBuilder
    {
        return (new RouteGroupBuilder($this, $this->collection))->middleware($middleware);
    }

    public function snapshot(): CompiledRouteCollection
    {
        return $this->collection->snapshot();
    }

    public function finalize(): CompiledRouteCollection
    {
        return $this->collection->finalize();
    }

    public function toArray(): array
    {
        return array_map(fn (CompiledRoute $route): array => $route->toArray(), $this->snapshot()->routes);
    }

    /** @internal */
    public function pathForName(string $name): string
    {
        return $this->collection->pathForName($name) ?? throw new RouteNotFoundException("Route [{$name}] not defined.");
    }

    /** @internal */
    public function templateForPath(string $path): RouteTemplate
    {
        return $this->collection->templateForPath($path);
    }
}
