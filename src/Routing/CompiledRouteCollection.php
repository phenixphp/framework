<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Router as AmpRouter;

use function Amp\Http\Server\Middleware\stackMiddleware;

readonly class CompiledRouteCollection
{
    /**
     * @param list<CompiledRoute> $routes
     * @param array<string, CompiledRoute> $named
     * @param array<string, RouteTemplate> $templates
     */
    public function __construct(
        public array $routes,
        public array $named,
        public array $templates,
    ) {
    }

    public function install(AmpRouter $router): void
    {
        foreach ($this->routes as $route) {
            $router->addRoute(
                $route->method->value,
                $route->path,
                stackMiddleware($route->requestHandler(), ...$route->resolveMiddlewares()),
            );
        }
    }
}
