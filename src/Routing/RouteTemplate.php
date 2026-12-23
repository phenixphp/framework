<?php

declare(strict_types=1);

namespace Phenix\Routing;

use FastRoute\DataGenerator\GroupCountBased as RouteDataGenerator;
use FastRoute\Dispatcher;
use FastRoute\Dispatcher\GroupCountBased as RouteDispatcher;
use FastRoute\RouteParser\Std;
use InvalidArgumentException;
use Stringable;

use function array_key_exists;
use function in_array;
use function is_scalar;
use function is_string;

/** @internal */
class RouteTemplate
{
    /** @var list<list<string|array{string, string}>> */
    private array $variants;

    /** @var list<string> */
    public readonly array $params;

    /** @var array<string, string> */
    public readonly array $constraints;

    private RouteDispatcher|null $dispatcher = null;

    public function __construct(string $path)
    {
        $this->variants = self::variants($path);
        $params = [];
        $constraints = [];

        foreach ($this->variants[array_key_last($this->variants)] as $part) {
            if (is_string($part)) {
                if (str_contains($part, '{') || str_contains($part, '}')) {
                    throw new InvalidArgumentException("Malformed placeholder in route [{$path}].");
                }

                continue;
            }

            [$name, $pattern] = $part;
            $params[] = $name;

            if ($pattern === '') {
                throw new InvalidArgumentException("Empty pattern for route parameter [{$name}].");
            }

            if ($pattern !== Std::DEFAULT_DISPATCH_REGEX) {
                $constraints[$name] = $pattern;
            }
        }

        $this->params = $params;
        $this->constraints = $constraints;
    }

    /** Register every optional variant in the same order used for URL validation. */
    public function register(RouteDataGenerator $generator, string $method): void
    {
        foreach ($this->variants as $variant) {
            $generator->addRoute($method, $variant, true);
        }
    }

    public function validate(): void
    {
        $this->dispatcher ??= $this->compile();
    }

    /** @return list<string> */
    public static function parameters(string $path): array
    {
        return (new self($path))->params;
    }

    public static function render(string $path, array &$parameters): string
    {
        return (new self($path))->renderPath($parameters);
    }

    public function renderPath(array &$parameters): string
    {
        $variants = $this->variants;
        $selected = '';
        $used = [];

        foreach ($variants as $index => $variant) {
            $candidate = self::renderVariant($variant, $parameters, $index === 0);

            if ($candidate === null) {
                break;
            }

            [$rendered, $consumed] = $candidate;

            if ($index === 0 || $consumed !== $used) {
                $selected = $rendered;
                $used = $consumed;
            }
        }

        $unused = array_diff_key(array_intersect_key(array_flip($this->params), $parameters), $used);

        if ($unused !== []) {
            $name = array_key_first($unused);

            throw new InvalidArgumentException("Route parameter [{$name}] requires the preceding optional parameters.");
        }

        if ($used !== []) {
            $this->dispatcher ??= $this->compile();
            $match = $this->dispatcher->dispatch('GET', rawurldecode($selected));

            if ($match[0] !== Dispatcher::FOUND || $match[2] !== $used) {
                throw new InvalidArgumentException('Route parameters do not match their patterns or resolve ambiguously.');
            }
        }

        $parameters = array_diff_key($parameters, $used);

        return $selected;
    }

    private function compile(): RouteDispatcher
    {
        $generator = new RouteDataGenerator();

        $this->register($generator, 'GET');
        $data = $generator->getData();

        foreach ($data[1]['GET'] ?? [] as $chunk) {
            if (@preg_match($chunk['regex'], '') === false) {
                throw new InvalidArgumentException('Invalid route pattern.');
            }
        }

        return new RouteDispatcher($data);
    }

    /**
     * @param list<string|array{string, string}> $variant
     * @return array{string, array<string, string>}|null
     */
    private static function renderVariant(array $variant, array $parameters, bool $required): array|null
    {
        $rendered = '';
        $consumed = [];

        foreach ($variant as $part) {
            if (is_string($part)) {
                $rendered .= $part;

                continue;
            }

            [$name] = $part;

            if (! array_key_exists($name, $parameters)) {
                if ($required) {
                    throw new InvalidArgumentException("Missing route parameter [{$name}].");
                }

                return null;
            }

            $value = self::segment($name, $parameters[$name]);
            $rendered .= rawurlencode($value);
            $consumed[$name] = $value;
        }

        return [$rendered, $consumed];
    }

    private static function segment(string $name, mixed $value): string
    {
        if (! is_scalar($value) && ! $value instanceof Stringable) {
            throw new InvalidArgumentException("Route parameter [{$name}] must be a scalar or stringable value.");
        }

        $value = (string) $value;

        if (in_array($value, ['', '.', '..'], true) || str_contains($value, '/')) {
            throw new InvalidArgumentException("Route parameter [{$name}] must be a single path segment.");
        }

        return $value;
    }

    /** @return list<list<string|array{string, string}>> */
    private static function variants(string $path): array
    {
        if (str_ends_with($path, '/?')) {
            $path = substr($path, 0, -2);
        }

        return (new Std())->parse($path === '' ? '/' : $path);
    }
}
