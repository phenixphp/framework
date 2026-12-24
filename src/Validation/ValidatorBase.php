<?php

declare(strict_types=1);

namespace Phenix\Validation;

use Adbar\Dot;
use Phenix\Validation\Constants\ValidationAction;
use Phenix\Validation\Contracts\Type;
use Phenix\Validation\Types\Arr;
use Phenix\Validation\Types\ArrList;
use Phenix\Validation\Types\ArrType;
use Phenix\Validation\Types\Collection;

use function array_is_list;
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
    protected array $invalidContainerTypes = [];

    protected function getInvalidData(): array
    {
        $invalid = new Dot();
        $rejectedArrays = [];

        foreach (array_keys($this->failing) as $path) {
            $path = (string) $path;

            if (isset($this->invalidContainerTypes[$path]) || $this->hasRejectedAncestor($path, $rejectedArrays)) {
                continue;
            }

            if ($this->addInvalidValue($invalid, $path)) {
                $rejectedArrays[$path] = true;
            }
        }

        // A structural error is represented by its failing children when available.
        foreach ($this->invalidContainerTypes as $path => $_) {
            $path = (string) $path;

            if (! $invalid->has($path)) {
                $invalid->set($path, $this->data->get($path));
            }
        }

        return $invalid->all();
    }

    protected function getDataFromKeys(array $keys)
    {
        $validated = new ValidationData();
        $lists = [];

        if ($this->dottedPaths !== []) {
            $keys = $this->parentsFirst($keys);
        }

        foreach ($keys as $key) {
            $key = (string) $key;

            if (($this->validated[$key] ?? null) === ValidationAction::BUILD_CONTAINER) {
                $type = $this->typesByPath[$key] ?? null;

                if ($type instanceof Arr && array_is_list($this->data->get($key))) {
                    $lists[] = $key;
                }

                $validated->set($key, $this->emptyContainer($key, $type));

                continue;
            }

            $value = $this->data->get($key);

            if ($value !== null || $this->data->has($key)) {
                $validated->set($key, $value);
            }
        }

        $this->restoreListOrder($validated, $lists);

        return $validated->all();
    }

    private function emptyContainer(string $path, Type|null $type): array
    {
        // Explicit index rules may visit a later item before the list definition.
        if ($this->dottedPaths !== [] && ($type instanceof ArrList || $type instanceof Collection)) {
            return array_fill(0, count($this->data->get($path)), []);
        }

        return [];
    }

    /** @param list<string> $lists */
    private function restoreListOrder(Dot $validated, array $lists): void
    {
        foreach ($lists as $path) {
            $projected = $validated->get($path);

            if (array_is_list($projected)) {
                continue;
            }

            // The source is a list. Sort only selected indices without filling gaps.
            ksort($projected, SORT_NUMERIC);
            $validated->set($path, $projected);
        }
    }

    /** @param array<string, true> $rejectedArrays */
    private function hasRejectedAncestor(string $path, array $rejectedArrays): bool
    {
        $offset = 0;

        while (($dot = strpos($path, '.', $offset)) !== false) {
            if (isset($rejectedArrays[substr($path, 0, $dot)])) {
                return true;
            }

            $offset = $dot + 1;
        }

        return false;
    }

    /** @return bool Whether the rejected array was copied in full. */
    private function addInvalidValue(Dot $invalid, string $path): bool
    {
        $type = $this->typesByPath[$path] ?? null;
        $keepValue = $type instanceof ArrType;

        if (($this->validated[$path] ?? null) === ValidationAction::BUILD_CONTAINER && ! $keepValue) {
            if (! $invalid->has($path)) {
                $invalid->set($path, []);
            }

            return false;
        }

        $value = $this->data->get($path);

        if ($value !== null || $this->data->has($path)) {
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
