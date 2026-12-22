<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Amp\Sync\LocalMutex;
use Closure;

class RouteGroupBuilder extends RouteBuilder
{
    protected string $basePrefix;

    protected string $prefix = '';

    protected Closure $group;

    private Router|null $router = null;

    private LocalMutex|null $materializationLock = null;

    private int $revision = 0;

    public function __construct(string $prefix = '', string $name = '', array $middleware = [])
    {
        $this->basePrefix = $prefix;
        $this->baseName = trim($name, '.');
        $this->name = $this->baseName;
        $this->prefix = trim($prefix, '/');
        $this->middlewares = $middleware;
    }

    public function name(string $name): self
    {
        $name = trim($name, '.');
        $this->name = $this->baseName === '' || $name === ''
            ? "{$this->baseName}{$name}"
            : "{$this->baseName}.{$name}";

        $this->changed();

        return $this;
    }

    public function prefix(string $prefix): self
    {
        $this->prefix = trim(trim($this->basePrefix, '/') . '/' . trim($prefix, '/'), '/');

        $this->changed();

        return $this;
    }

    public function middleware(array|string|Middleware $middleware): self
    {
        $items = $middleware instanceof Middleware ? [$middleware] : (array) $middleware;
        $this->middlewares = array_merge($this->middlewares, $items);
        $this->changed();

        return $this;
    }

    public function group(Closure $closure): self
    {
        $this->group = $closure;
        $this->changed();

        return $this;
    }

    public function toArray(): array
    {
        if ($this->router === null) {
            $this->materializationLock ??= new LocalMutex();
            $lock = $this->materializationLock->acquire();

            try {
                while ($this->router === null) {
                    $revision = $this->revision;
                    $router = new Router($this->name, $this->prefix, $this->middlewares);
                    ($this->group)($router);

                    if ($revision === $this->revision) {
                        $router->observeChanges(fn () => parent::changed());
                        $this->router = $router;
                    }
                }
            } finally {
                $lock->release();
            }
        }

        return $this->router->toArray();
    }

    protected function changed(): void
    {
        ++$this->revision;
        $this->router = null;
        parent::changed();
    }
}
