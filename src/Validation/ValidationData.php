<?php

declare(strict_types=1);

namespace Phenix\Validation;

use Adbar\Dot;
use stdClass;

use function array_key_exists;
use function is_array;
use function is_string;

/** @internal */
class ValidationData extends Dot
{
    public function get($key = null, $default = null): mixed
    {
        if (! is_string($key) || ! str_contains($key, '.')) {
            return parent::get($key, $default);
        }

        // An array owns its descendants, even when a literal dotted key also exists.
        $offset = 0;

        while (($dot = strpos($key, '.', $offset)) !== false) {
            $prefix = substr($key, 0, $dot);
            $offset = $dot + 1;

            if (is_array($this->items[$prefix] ?? null)) {
                return $this->readPath($this->items[$prefix], substr($key, $offset), $default);
            }
        }

        return array_key_exists($key, $this->items) ? $this->items[$key] : $default;
    }

    public function has($keys): bool
    {
        $keys = (array) $keys;
        $missing = new stdClass();

        foreach ($keys as $key) {
            if ($this->get($key, $missing) === $missing) {
                return false;
            }
        }

        return $keys !== [];
    }

    /** @return list<string> */
    public function scalarParents(string $path): array
    {
        $parents = [];
        $offset = 0;

        while (($dot = strpos($path, '.', $offset)) !== false) {
            $prefix = substr($path, 0, $dot);
            $offset = $dot + 1;

            if (is_array($this->items[$prefix] ?? null)) {
                // The nested value takes precedence over the literal key.
                break;
            }

            if (array_key_exists($prefix, $this->items)) {
                $parents[] = $prefix;
            }
        }

        return $parents !== [] && $this->has($path) ? $parents : [];
    }

    private function readPath(array $items, string $path, mixed $default): mixed
    {
        // Reading by value avoids copying the collection for every indexed lookup.
        foreach (explode('.', $path) as $segment) {
            if (! is_array($items) || ! array_key_exists($segment, $items)) {
                return $default;
            }

            $items = $items[$segment];
        }

        return $items;
    }
}
