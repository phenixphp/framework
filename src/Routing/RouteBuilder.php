<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Closure;
use Phenix\Contracts\Arrayable;
use Phenix\Http\Constants\HttpMethod;
use Phenix\Http\Requests\ClosureRequestHandler;

use function is_string;

class RouteBuilder implements Arrayable
{
    protected string|null $baseName = null;

    protected string $name = '';

    private Closure|null $onChange = null;

    /**
     * @var array<int, string>
     */
    protected array $parameters = [];

    /**
     * @var array<int, \Amp\Http\Server\Middleware|string|null>
     */
    protected array $middlewares = [];

    public function __construct(
        protected HttpMethod $method,
        protected string $path,
        protected ClosureRequestHandler $closure,
        string|null $name = null,
        array $middleware = [],
    ) {
        $this->parameters = $this->extractParams($path);
        $this->baseName = $name;
        $this->middleware($middleware);
    }

    public function name(string $name): self
    {
        $base = trim($this->baseName ?? '', '.');
        $name = trim($name, '.');
        $this->name = $base === '' || $name === '' ? $name : "{$base}.{$name}";
        $this->changed();

        return $this;
    }

    public function middleware(array|string|Middleware $middleware): self
    {
        $items = $middleware instanceof Middleware ? [$middleware] : (array) $middleware;

        foreach ($items as $item) {
            $this->pushMiddleware(is_string($item) ? new $item() : $item);
        }

        $this->changed();

        return $this;
    }

    /** @internal */
    public function observeChanges(Closure $onChange): void
    {
        $this->onChange = $onChange;
    }

    protected function changed(): void
    {
        if ($this->onChange !== null) {
            ($this->onChange)();
        }
    }

    public function toArray(): array
    {
        return [
            $this->method,
            '/' . trim($this->path, '/'),
            $this->closure,
            $this->middlewares,
            trim($this->name, '.'),
            $this->parameters,
        ];
    }

    protected function extractParams(string $path): array
    {
        return RouteTemplate::parameters($path);
    }

    protected function pushMiddleware(Middleware $middleware): void
    {
        $this->middlewares[] = $middleware;
    }
}
