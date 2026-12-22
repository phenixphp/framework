<?php

declare(strict_types=1);

namespace Phenix\Routing;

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
    /** @return list<string> */
    public static function parameters(string $path): array
    {
        return array_values(self::variantParameters(self::variants($path)));
    }

    public static function render(string $path, array &$parameters): string
    {
        $variants = self::variants($path);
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

        $unused = array_diff_key(array_intersect_key(self::variantParameters($variants), $parameters), $used);

        if ($unused !== []) {
            $name = array_key_first($unused);

            throw new InvalidArgumentException("Route parameter [{$name}] requires the preceding optional parameters.");
        }

        $parameters = array_diff_key($parameters, $used);

        return $selected;
    }

    /**
     * @param list<list<string|array{string, string}>> $variants
     * @return array<string, string>
     */
    private static function variantParameters(array $variants): array
    {
        $names = [];

        foreach ($variants[array_key_last($variants)] as $part) {
            if (! is_string($part)) {
                $names[$part[0]] = $part[0];
            }
        }

        return $names;
    }

    /**
     * @param list<string|array{string, string}> $variant
     * @return array{string, array<string, true>}|null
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

            [$name, $pattern] = $part;

            if (! array_key_exists($name, $parameters)) {
                if ($required) {
                    throw new InvalidArgumentException("Missing route parameter [{$name}].");
                }

                return null;
            }

            $rendered .= self::encode($name, $pattern, $parameters[$name]);
            $consumed[$name] = true;
        }

        return [$rendered, $consumed];
    }

    private static function encode(string $name, string $pattern, mixed $value): string
    {
        if (! is_scalar($value) && ! $value instanceof Stringable) {
            throw new InvalidArgumentException("Route parameter [{$name}] must be a scalar or stringable value.");
        }

        $value = (string) $value;

        if (in_array($value, ['', '.', '..'], true) || str_contains($value, '/')) {
            throw new InvalidArgumentException("Route parameter [{$name}] must be a single path segment.");
        }

        if (preg_match("~\\A(?:{$pattern})\\z~", $value) !== 1) {
            throw new InvalidArgumentException("Route parameter [{$name}] does not match its pattern.");
        }

        return rawurlencode($value);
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
