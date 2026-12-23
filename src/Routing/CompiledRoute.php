<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Closure;
use Phenix\App;
use Phenix\Http\Constants\HttpMethod;
use Phenix\Http\Requests\ClosureRequestHandler;

use function is_string;

readonly class CompiledRoute
{
    /**
     * @param Closure|array{class-string, string} $handler
     * @param list<Middleware|class-string<Middleware>> $middlewares
     */
    public function __construct(
        public HttpMethod $method,
        public string $path,
        public string $name,
        public Closure|array $handler,
        public array $middlewares,
        public RouteTemplate $template,
        private string $requestClass,
    ) {
    }

    public function action(): string
    {
        if ($this->handler instanceof Closure) {
            return 'Closure';
        }

        [$controller, $method] = $this->handler;

        return "{$controller}@{$method}";
    }

    public function requestHandler(): ClosureRequestHandler
    {
        $handler = $this->handler;

        if (! $handler instanceof Closure) {
            [$controller, $method] = $handler;
            $handler = App::make($controller)->{$method}(...);
        }

        return new ClosureRequestHandler($handler, $this->requestClass);
    }

    /** @return list<Middleware> */
    public function resolveMiddlewares(): array
    {
        return array_map(static function (Middleware|string $item): Middleware {
            if (! is_string($item)) {
                return $item;
            }

            return App::has($item) ? App::make($item) : new $item();
        }, $this->middlewares);
    }

    public function toArray(): array
    {
        return [
            $this->method,
            $this->path,
            $this->requestHandler(),
            $this->resolveMiddlewares(),
            $this->name,
            $this->template->params,
        ];
    }
}
