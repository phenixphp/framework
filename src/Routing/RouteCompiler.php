<?php

declare(strict_types=1);

namespace Phenix\Routing;

use Amp\Http\Server\Middleware;
use Closure;
use FastRoute\BadRouteException;
use FastRoute\DataGenerator\GroupCountBased as RouteDataGenerator;
use FastRoute\RouteParser\Std;
use InvalidArgumentException;
use LogicException;
use Phenix\Http\FormRequest;
use Phenix\Http\Request;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Traversable;

use function count;
use function is_string;

class RouteCompiler
{
    /** @param list<RouteDefinition> $definitions */
    public function compile(array $definitions): CompiledRouteCollection
    {
        $generator = new RouteDataGenerator();
        $routes = [];
        $named = [];
        $templates = [];

        foreach ($definitions as $definition) {
            $method = $definition->method->value;
            $path = $definition->path();
            $name = $definition->name();

            if ($name !== '' && isset($named[$name])) {
                $first = $named[$name];

                throw new LogicException("Duplicate route name [{$name}] for {$first->method->value} {$first->path} and {$method} {$path}.");
            }

            try {
                $template = $templates[$path] ??= new RouteTemplate($path);
                $template->validate();
                $template->register($generator, $method);

                $this->registerTrailingSlashRedirect($generator, $method, $path);

                $middlewares = $this->validatedMiddlewares($definition);

                $route = new CompiledRoute(
                    $definition->method,
                    $path,
                    $name,
                    $definition->handler,
                    $middlewares,
                    $template,
                    $this->requestClass($definition->handler),
                );
            } catch (BadRouteException|InvalidArgumentException $error) {
                throw new InvalidArgumentException("Invalid route [{$method} {$path}]. {$error->getMessage()}", previous: $error);
            }

            $routes[] = $route;

            if ($name !== '') {
                $named[$name] = $route;
            }
        }

        return new CompiledRouteCollection($routes, $named, $templates);
    }

    private function registerTrailingSlashRedirect(RouteDataGenerator $generator, string $method, string $path): void
    {
        // Amp also installs a redirect for the trailing slash.
        if ($path === '/?' || ! str_ends_with($path, '/?')) {
            return;
        }

        foreach ((new Std())->parse(substr($path, 0, -1)) as $variant) {
            $generator->addRoute($method, $variant, true);
        }
    }

    /** @return list<Middleware|class-string<Middleware>> */
    private function validatedMiddlewares(RouteDefinition $definition): array
    {
        $middlewares = $definition->middlewares();

        foreach ($middlewares as $middleware) {
            if (! $middleware instanceof Middleware && (! is_string($middleware) || ! is_a($middleware, Middleware::class, true))) {
                throw new InvalidArgumentException('Route middleware must implement Middleware.');
            }
        }

        return $middlewares;
    }

    private function requestClass(Closure|array $handler): string
    {
        $reflector = $handler instanceof Closure
            ? new ReflectionFunction($handler)
            : $this->reflectAction($handler);

        if ($reflector->getNumberOfRequiredParameters() > 1) {
            throw new InvalidArgumentException('Route handlers accept a single request.');
        }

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

    private function reflectAction(array $handler): ReflectionMethod
    {
        if (! array_is_list($handler) || count($handler) !== 2 || ! is_string($handler[0]) || ! is_string($handler[1])) {
            throw new InvalidArgumentException('Expected a [controller class, method] handler.');
        }

        [$controller, $method] = $handler;

        if ((! class_exists($controller) && ! interface_exists($controller)) || ! method_exists($controller, $method)) {
            throw new InvalidArgumentException("Unknown action [{$controller}@{$method}].");
        }

        $reflector = new ReflectionMethod($controller, $method);

        if (! $reflector->isPublic() || $reflector->isConstructor()) {
            throw new InvalidArgumentException("Invalid action [{$controller}@{$method}].");
        }

        return $reflector;
    }

    /** @return list<class-string<FormRequest>> */
    private function formRequestTypes(ReflectionType $type, ReflectionFunctionAbstract $handler): array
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
    private function acceptsRequest(ReflectionType $type, string $request, ReflectionFunctionAbstract $handler): bool
    {
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            $requiresAll = $type instanceof ReflectionIntersectionType;

            foreach ($type->getTypes() as $member) {
                if ($this->acceptsRequest($member, $request, $handler) !== $requiresAll) {
                    return ! $requiresAll;
                }
            }

            return $requiresAll;
        }

        return $type instanceof ReflectionNamedType
            && match ($type->getName()) {
                'mixed', 'object' => true,
                'iterable' => is_a($request, Traversable::class, true),
                'callable' => method_exists($request, '__invoke'),
                default => is_a($request, $this->typeName($type, $handler), true),
            };
    }

    private function typeName(ReflectionNamedType $type, ReflectionFunctionAbstract $handler): string
    {
        $scope = $handler instanceof ReflectionMethod ? $handler->getDeclaringClass() : $handler->getClosureScopeClass();

        return match ($type->getName()) {
            'self' => $scope?->getName() ?? 'self',
            'parent' => ($scope?->getParentClass() ?: null)?->getName() ?? 'parent',
            default => $type->getName(),
        };
    }
}
