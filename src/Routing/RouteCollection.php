<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Closure;
use LogicException;
use Phenix\Http\Constants\HttpMethod;
use Throwable;

use function count;

/** @internal */
class RouteCollection
{
    /** @var list<RouteDefinition> */
    private array $definitions = [];

    /** @var list<RouteAttributes> */
    private array $groups = [];

    private CompiledRouteCollection|null $compiled = null;

    public function __construct(private readonly RouteAttributes $base)
    {
    }

    public function add(HttpMethod $method, string $path, Closure|array $handler): RouteBuilder
    {
        $this->assertMutable();
        $definition = new RouteDefinition($method, $path, $handler, [$this->base, ...$this->groups]);
        $this->definitions[] = $definition;

        return new RouteBuilder($this, $definition);
    }

    public function group(RouteAttributes $attributes, Closure $callback): void
    {
        $this->assertMutable();
        $start = count($this->definitions);
        $this->groups[] = $attributes;

        try {
            $callback();
        } catch (Throwable $error) {
            array_splice($this->definitions, $start);

            throw $error;
        } finally {
            array_pop($this->groups);
        }
    }

    public function assertMutable(): void
    {
        if ($this->compiled !== null) {
            throw new LogicException('Route registration is closed.');
        }
    }

    public function pathForName(string $name): string|null
    {
        if ($this->compiled !== null) {
            return $this->compiled->named[$name]->path ?? null;
        }

        if ($name !== '') {
            foreach ($this->definitions as $definition) {
                if ($definition->name() === $name) {
                    return $definition->path();
                }
            }
        }

        return null;
    }

    public function templateForPath(string $path): RouteTemplate
    {
        return $this->compiled->templates[$path] ?? new RouteTemplate($path);
    }

    public function snapshot(): CompiledRouteCollection
    {
        return $this->compiled ?? (new RouteCompiler())->compile($this->definitions);
    }

    public function finalize(): CompiledRouteCollection
    {
        if ($this->groups !== []) {
            throw new LogicException('Cannot finalize routes inside an active group.');
        }

        return $this->compiled ??= $this->snapshot();
    }
}
