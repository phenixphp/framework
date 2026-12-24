<?php

declare(strict_types=1);

namespace Phenix\Validation;

use Adbar\Dot;
use Phenix\Validation\Constants\ValidationAction;
use Phenix\Validation\Contracts\Type;
use Phenix\Validation\Types\Arr;
use Phenix\Validation\Types\ArrList;
use Phenix\Validation\Types\Collection;
use Phenix\Validation\Types\Dictionary;

use function count;
use function is_array;

/** @internal */
abstract class ValidatorBase
{
    protected Dot $data;

    protected array $failing = [];

    /** @var array<string, ValidationAction> */
    protected array $validated = [];

    /** @var array<string, Type> */
    protected array $typesByPath = [];

    /** @var array<string, true> */
    protected array $dottedPaths = [];

    /** @var array<string, true> */
    protected array $invalidDictionaryTypes = [];

    protected function getInvalidData(): array
    {
        $invalid = new Dot();
        $rejectedArrays = [];

        foreach (array_keys($this->failing) as $path) {
            $path = (string) $path;

            if (isset($this->invalidDictionaryTypes[$path]) || $this->hasRejectedAncestor($path, $rejectedArrays)) {
                continue;
            }

            if ($this->addInvalidValue($invalid, $path)) {
                $rejectedArrays[] = $path;
            }
        }

        // A structural error is represented by its failing children when available.
        foreach ($this->invalidDictionaryTypes as $path => $_) {
            $path = (string) $path;

            if (! $invalid->has($path)) {
                $invalid->set($path, $this->data->get($path));
            }
        }

        return $invalid->all();
    }

    protected function getDataFromKeys(array $keys)
    {
        $validated = new Dot();

        if ($this->dottedPaths !== []) {
            $keys = $this->parentsFirst($keys);
        }

        foreach ($keys as $key) {
            $key = (string) $key;

            if (($this->validated[$key] ?? null) === ValidationAction::BUILD_CONTAINER) {
                $container = [];
                $type = $this->typesByPath[$key] ?? null;

                // Explicit index rules may visit a later item before the list definition.
                if ($this->dottedPaths !== [] && ($type instanceof ArrList || $type instanceof Collection)) {
                    $container = array_fill(0, count($this->data->get($key)), []);
                }

                $validated->set($key, $container);

                continue;
            }

            $value = $this->data->get($key);

            if ($value !== null || $this->data->has($key)) {
                $validated->set($key, $value);
            }
        }

        return $validated->all();
    }

    /** @param list<string> $rejectedArrays */
    private function hasRejectedAncestor(string $path, array $rejectedArrays): bool
    {
        foreach ($rejectedArrays as $parent) {
            if (str_starts_with($path, "{$parent}.")) {
                return true;
            }
        }

        return false;
    }

    /** @return bool Whether the rejected array was copied in full. */
    private function addInvalidValue(Dot $invalid, string $path): bool
    {
        $type = $this->typesByPath[$path] ?? null;
        $keepValue = $type instanceof Arr || $type instanceof Dictionary;

        if (($this->validated[$path] ?? null) === ValidationAction::BUILD_CONTAINER && ! $keepValue) {
            if (! $invalid->has($path)) {
                $invalid->set($path, []);
            }

            return false;
        }

        if ($this->data->has($path)) {
            $value = $this->data->get($path);
            $invalid->set($path, $value);

            return $keepValue && is_array($value);
        }

        if ($type?->isRequired()) {
            $invalid->set($path, null);
        }

        return false;
    }

    private function parentsFirst(array $keys): array
    {
        $ordered = [];

        foreach ($keys as $key) {
            if (isset($this->dottedPaths[$key])) {
                $path = (string) $key;
                $offset = 0;

                while (($dot = strpos($path, '.', $offset)) !== false) {
                    $parent = substr($path, 0, $dot);

                    if (isset($this->validated[$parent])) {
                        $ordered[$parent] = true;
                    }

                    $offset = $dot + 1;
                }
            }

            $ordered[$key] = true;
        }

        return array_keys($ordered);
    }
}
