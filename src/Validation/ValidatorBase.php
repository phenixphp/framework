<?php

declare(strict_types=1);

namespace Phenix\Validation;

use Adbar\Dot;
use Phenix\Validation\Constants\InvalidDataAction;
use Phenix\Validation\Constants\ValidationAction;
use Phenix\Validation\Contracts\Rule;
use Phenix\Validation\Contracts\Type;
use Phenix\Validation\Rules\IsArray;
use Phenix\Validation\Rules\IsCollection;
use Phenix\Validation\Rules\IsDictionary;
use Phenix\Validation\Rules\Nullable;
use Phenix\Validation\Rules\Optional;
use Phenix\Validation\Rules\Required;

use function array_is_list;
use function is_array;

/** @internal */
abstract class ValidatorBase
{
    protected ValidationData $data;

    protected array $failing = [];

    /** @var array<string, ValidationAction> */
    protected array $validated = [];

    /** @var array<string, true> */
    protected array $requiredFailures = [];

    /** @var array<string, true> */
    protected array $dottedPaths = [];

    /** @var array<string, true> */
    protected array $pendingScalarParents = [];

    /** @var array<string, InvalidDataAction> */
    protected array $invalidActions = [];

    protected function checkProjectionPath(string $path, string $field, string|int|null $parent, Type $type): void
    {
        if (isset($this->failing[$path])) {
            if ($type->isRequired()) {
                $this->requiredFailures[$path] = true;
            }

            return;
        }

        if (isset($this->pendingScalarParents[$path])) {
            $this->recordFailure($path, IsArray::new()->setField($path));

            return;
        }

        if (! str_contains($field, '.')) {
            return;
        }

        $this->dottedPaths[$path] = true;

        // Only root-level literal keys can compete with a scalar parent.
        if ($parent !== null) {
            return;
        }

        foreach ($this->data->scalarParents($path) as $prefix) {
            if (! isset($this->validated[$prefix])) {
                $this->pendingScalarParents[$prefix] = true;
            } elseif (! isset($this->failing[$prefix])) {
                $this->recordFailure($prefix, IsArray::new()->setField($prefix));
            }
        }
    }

    protected function recordFailure(string $path, Rule $rule): void
    {
        $message = $rule->message();

        if ($message === null && ($rule instanceof Optional || $rule instanceof Nullable)) {
            $message = Required::new()->setField($path)->message();
        }

        $this->failing[$path][] = $message;

        if (($rule instanceof IsDictionary || $rule instanceof IsCollection) && is_array($this->data->get($path))) {
            $this->invalidActions[$path] ??= InvalidDataAction::BUILD_CONTAINER;
        } else {
            $this->invalidActions[$path] = InvalidDataAction::COPY_VALUE;
        }
    }

    protected function getInvalidData(): array
    {
        $invalid = new Dot();

        foreach ($this->rejectedPaths() as $path => $_) {
            $path = (string) $path;
            $value = $this->data->get($path);

            if ($value !== null || isset($this->requiredFailures[$path]) || $this->data->has($path)) {
                $invalid->set($path, $value);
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
                if (array_is_list($this->data->get($key))) {
                    $lists[] = $key;
                }

                $validated->set($key, []);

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

    /** @return array<string, InvalidDataAction> */
    private function rejectedPaths(): array
    {
        $paths = $this->invalidActions;

        foreach ($this->invalidActions as $path => $_) {
            $path = (string) $path;
            $offset = 0;

            while (($dot = strpos($path, '.', $offset)) !== false) {
                $parent = substr($path, 0, $dot);
                $action = $this->invalidActions[$parent] ?? null;

                if ($action === InvalidDataAction::COPY_VALUE) {
                    unset($paths[$path]);

                    break;
                }

                // A structural failure falls back to the original only without failing children.
                if ($action === InvalidDataAction::BUILD_CONTAINER) {
                    unset($paths[$parent]);
                }

                $offset = $dot + 1;
            }
        }

        return $paths;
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
