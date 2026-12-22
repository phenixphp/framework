<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Closure;
use InvalidArgumentException;
use Phenix\App;
use Phenix\Contracts\Arrayable;
use Phenix\Http\Constants\HttpMethod;
use Phenix\Http\FormRequest;
use Phenix\Http\Request;
use Phenix\Http\Requests\ClosureRequestHandler;
use Phenix\Routing\Exceptions\RouteNotFoundException;
use Phenix\Util\Str;
use ReflectionClass;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Traversable;

use function count;
use function is_array;

class Router implements Arrayable
{
    /** @var list<RouteBuilder> */
    private array $collection = [];

    /** @var array<string, string>|null */
    private array|null $namedPaths = null;

    private int $revision = 0;

    private Closure|null $onChange = null;

    public function __construct(
        private string $baseName = '',
        private string $prefix = '',
        private array $middleware = [],
    ) {
    }

    /**
     * @param Closure|array<int, string> $handler
     */
    public function get(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->addRoute(HttpMethod::GET, $path, $handler);
    }

    public function post(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->addRoute(HttpMethod::POST, $path, $handler);
    }

    public function put(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->addRoute(HttpMethod::PUT, $path, $handler);
    }

    public function patch(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->addRoute(HttpMethod::PATCH, $path, $handler);
    }

    public function delete(string $path, Closure|array $handler): RouteBuilder
    {
        return $this->addRoute(HttpMethod::DELETE, $path, $handler);
    }

    public function group(Closure $closure): RouteGroupBuilder
    {
        $group = new RouteGroupBuilder($this->prefix, $this->baseName, $this->middleware);
        $group->group($closure);

        $this->register($group);

        return $group;
    }

    public function name(string $name): RouteGroupBuilder
    {
        $group = new RouteGroupBuilder($this->prefix, $this->baseName, $this->middleware);
        $group->name($name);

        $this->register($group);

        return $group;
    }

    public function prefix(string $prefix): RouteGroupBuilder
    {
        $group = new RouteGroupBuilder($this->prefix, $this->baseName, $this->middleware);
        $group->prefix($prefix);

        $this->register($group);

        return $group;
    }

    public function middleware(array|string|Middleware $middleware): RouteGroupBuilder
    {
        $group = new RouteGroupBuilder($this->prefix, $this->baseName, $this->middleware);
        $group->middleware($middleware);

        $this->register($group);

        return $group;
    }

    /**
     * @return array<int, array>
     */
    public function toArray(): array
    {
        return array_reduce($this->collection, function (array $routes, Arrayable $item) {
            if ($item instanceof RouteGroupBuilder) {
                return array_merge($routes, $item->toArray());
            }

            array_push($routes, $item->toArray());

            return $routes;
        }, []);
    }

    /** @internal */
    public function pathForName(string $name): string
    {
        while ($this->namedPaths === null) {
            $revision = $this->revision;
            $paths = [];

            foreach ($this->toArray() as [, $path, , , $routeName]) {
                if ($routeName !== '') {
                    $paths[$routeName] ??= $path;
                }
            }

            if ($revision === $this->revision) {
                $this->namedPaths = $paths;
            }
        }

        return $this->namedPaths[$name] ?? throw new RouteNotFoundException("Route [{$name}] not defined.");
    }

    /** @internal */
    public function observeChanges(Closure $onChange): void
    {
        $this->onChange = $onChange;
    }

    private function register(RouteBuilder $builder): void
    {
        $builder->observeChanges($this->changed(...));
        $this->collection[] = $builder;
        $this->changed();
    }

    private function changed(): void
    {
        ++$this->revision;
        $this->namedPaths = null;

        if ($this->onChange !== null) {
            ($this->onChange)();
        }
    }

    private function addRoute(HttpMethod $method, string $path, Closure|array $handler): RouteBuilder
    {
        $prefix = Str::finish(trim($this->prefix, '/'), '/');
        $path = trim($path, '/');

        $route = new RouteBuilder(
            $method,
            Str::start(rtrim("{$prefix}{$path}", '/'), '/'),
            $this->callable($handler),
            $this->baseName,
            $this->middleware
        );

        $this->register($route);

        return $route;
    }

    /**
     * @param array<int, string> $handler
     */
    private function callable(Closure|array $handler): ClosureRequestHandler
    {
        if (is_array($handler)) {
            [$controller, $method] = $handler;

            $controller = App::make($controller);

            $handler = $controller->{$method}(...);
        }

        return new ClosureRequestHandler($handler, $this->resolveClosureParam($handler));
    }

    private function resolveClosureParam(Closure $closure): string
    {
        $reflector = new ReflectionFunction($closure);
        $type = ($reflector->getParameters()[0] ?? null)?->getType();

        if ($type === null) {
            return Request::class;
        }

        $candidates = array_values(array_filter(
            array_unique($this->formRequestTypes($type, $reflector)),
            fn (string $class): bool => $this->acceptsRequest($type, $class, $reflector)
                && (new ReflectionClass($class))->isInstantiable()
        ));

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        if ($candidates === [] && $this->acceptsRequest($type, Request::class, $reflector)) {
            return Request::class;
        }

        throw new InvalidArgumentException("Route handler request parameter [{$type}] is incompatible or ambiguous.");
    }

    /** @return list<class-string<FormRequest>> */
    private function formRequestTypes(ReflectionType $type, ReflectionFunction $handler): array
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $this->typeName($type, $handler);

            return is_subclass_of($name, FormRequest::class) ? [$name] : [];
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            return array_merge([], ...array_map(
                fn (ReflectionType $member): array => $this->formRequestTypes($member, $handler),
                $type->getTypes()
            ));
        }

        return [];
    }

    /** @param class-string<Request> $request */
    private function acceptsRequest(ReflectionType $type, string $request, ReflectionFunction $handler): bool
    {
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->acceptsRequest($member, $request, $handler)) {
                    return true;
                }
            }

            return false;
        }

        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if (! $this->acceptsRequest($member, $request, $handler)) {
                    return false;
                }
            }

            return true;
        }

        return $type instanceof ReflectionNamedType
            && match ($type->getName()) {
                'mixed', 'object' => true,
                'iterable' => is_a($request, Traversable::class, true),
                'callable' => method_exists($request, '__invoke'),
                default => is_a($request, $this->typeName($type, $handler), true),
            };
    }

    private function typeName(ReflectionNamedType $type, ReflectionFunction $handler): string
    {
        $scope = $handler->getClosureScopeClass();

        return match ($type->getName()) {
            'self' => $scope?->getName() ?? 'self',
            'parent' => ($scope?->getParentClass() ?: null)?->getName() ?? 'parent',
            default => $type->getName(),
        };
    }
}
