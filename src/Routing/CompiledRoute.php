<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Closure;
use LogicException;
use Phenix\App;
use Phenix\Http\Constants\HttpMethod;
use Phenix\Http\Requests\ClosureRequestHandler;
use ReflectionClass;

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

            if (! App::has($controller)) {
                throw new LogicException("Route [{$this->method->value} {$this->path}] requires a controller binding for [{$controller}].");
            }

            $instance = $this->resolveBinding($controller);

            if (! is_callable([$instance, $method])) {
                $actual = $instance::class;

                throw new LogicException("Route [{$this->method->value} {$this->path}] cannot call [{$controller}@{$method}] on [{$actual}].");
            }

            $handler = $instance->{$method}(...);
        }

        return new ClosureRequestHandler($handler, $this->requestClass);
    }

    /** @return list<Middleware> */
    public function resolveMiddlewares(): array
    {
        return array_map(function (Middleware|string $item): Middleware {
            if (! is_string($item)) {
                return $item;
            }

            if (App::has($item)) {
                return $this->resolveBinding($item);
            }

            $class = new ReflectionClass($item);

            if (! $class->isInstantiable() || $class->getConstructor()?->getNumberOfRequiredParameters() > 0) {
                throw new LogicException("Route [{$this->method->value} {$this->path}] requires a middleware binding for [{$item}].");
            }

            return new $item();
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

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private function resolveBinding(string $type): object
    {
        $instance = App::make($type);

        if (! $instance instanceof $type) {
            $actual = $instance::class;

            throw new LogicException("Route [{$this->method->value} {$this->path}] expected [{$type}], got [{$actual}].");
        }

        return $instance;
    }
}
