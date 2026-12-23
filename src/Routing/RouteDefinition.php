<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Closure;
use Phenix\Http\Constants\HttpMethod;

/** @internal */
readonly class RouteDefinition
{
    /** @param list<RouteAttributes> $groups */
    public function __construct(
        public HttpMethod $method,
        private string $path,
        public Closure|array $handler,
        private array $groups,
        public RouteAttributes $attributes = new RouteAttributes(),
    ) {
    }

    public function path(): string
    {
        $segments = [];

        foreach ($this->groups as $group) {
            $prefix = trim($group->prefix, '/');

            if ($prefix !== '') {
                $segments[] = $prefix;
            }
        }

        $segments[] = trim($this->path, '/');
        $path = rtrim(implode('/', $segments), '/');

        return "/{$path}";
    }

    public function name(): string
    {
        if ($this->attributes->name === null) {
            return '';
        }

        $names = [];

        foreach ([...$this->groups, $this->attributes] as $attributes) {
            $name = trim($attributes->name ?? '', '.');

            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode('.', $names);
    }

    public function middlewares(): array
    {
        $items = [];

        foreach ([...$this->groups, $this->attributes] as $attributes) {
            foreach ($attributes->middlewares as $middleware) {
                $items[] = $middleware;
            }
        }

        return $items;
    }
}
