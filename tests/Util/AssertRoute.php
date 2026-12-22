<?php

declare(strict_types=1);

namespace Tests\Util;

use Phenix\Http\Constants\HttpMethod;
use Phenix\Routing\Router;
use PHPUnit\Framework\Assert;

use function get_class;

class AssertRoute
{
    public function __construct(private array $route)
    {
        // ..
    }

    public static function from(Router|array $route)
    {
        if ($route instanceof Router) {
            $route = $route->toArray()[0];
        }

        return new self($route);
    }

    public function methodIs(HttpMethod $method): self
    {
        Assert::assertSame($method, $this->route[0]);

        return $this;
    }

    public function pathIs(string $path): self
    {
        Assert::assertSame($path, $this->route[1]);

        return $this;
    }

    public function hasMiddlewares(array $middlewares): self
    {
        $expected = array_map(fn ($middleware) => get_class($middleware), $this->route[3]);

        Assert::assertSame($middlewares, $expected);

        return $this;
    }

    public function nameIs(string $name): self
    {
        Assert::assertSame($name, $this->route[4]);

        return $this;
    }

    public function containsParameters(array $parameters): self
    {
        Assert::assertSame($parameters, $this->route[5]);

        return $this;
    }
}
