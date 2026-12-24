<?php

declare(strict_types=1);

namespace Phenix\Validation;

use ArrayIterator;
use Phenix\Contracts\Arrayable;
use Phenix\Validation\Constants\ValidationAction;
use Phenix\Validation\Contracts\Rule;
use Phenix\Validation\Contracts\Type;
use Phenix\Validation\Exceptions\InvalidData;
use Phenix\Validation\Rules\IsArray;
use Phenix\Validation\Rules\IsCollection;
use Phenix\Validation\Rules\IsDictionary;
use Phenix\Validation\Rules\Nullable;
use Phenix\Validation\Rules\Optional;
use Phenix\Validation\Rules\Required;
use Phenix\Validation\Rules\Requirement;
use Phenix\Validation\Types\ArrList;
use Phenix\Validation\Types\ArrType;
use Phenix\Validation\Types\Collection;

use function array_filter;
use function is_array;
use function is_null;

class Validator extends ValidatorBase
{
    protected ArrayIterator $rules;

    protected bool $stopOnFail = false;

    protected array $errors = [];

    public function __construct(Arrayable|array $data = [], array $rules = [])
    {
        $this->setData($data);
        $this->setRules($rules);
    }

    public function setRules(array $rules = []): self
    {
        $this->rules = new ArrayIterator($rules);

        return $this;
    }

    public function setData(Arrayable|array $data = []): self
    {
        if ($data instanceof Arrayable) {
            $data = $data->toArray();
        }

        $this->data = new ValidationData($data);

        return $this;
    }

    public function validate(): array
    {
        $this->runValidation();

        return $this->validated();
    }

    public function passes(): bool
    {
        $this->runValidation();

        return empty($this->failing);
    }

    public function fails(): bool
    {
        return ! $this->passes();
    }

    public function stopOnFailure(): self
    {
        $this->stopOnFail = true;

        return $this;
    }

    public function validated(): array
    {
        if (! empty($this->failing)) {
            $failures = array_keys($this->failing);

            $firstFailure = array_shift($failures);

            throw new InvalidData("Invalid data detected: {$firstFailure}");
        }

        return $this->getDataFromKeys(array_keys($this->validated));
    }

    public function failing(): array
    {
        return $this->failing;
    }

    public function invalid(): array
    {
        return $this->getInvalidData();
    }

    protected function runValidation(): void
    {
        $this->reset();

        $this->checkRules($this->rules);
    }

    protected function shouldStop(): bool
    {
        return $this->stopOnFail && ! empty($this->failing);
    }

    protected function reset(): void
    {
        $this->failing = [];
        $this->validated = [];
        $this->typesByPath = [];
        $this->dottedPaths = [];
        $this->invalidContainerTypes = [];
        $this->rules->rewind();
    }

    protected function checkRules(ArrayIterator $rules, string|int|null $parent = null): void
    {
        while ($rules->valid() && ! $this->shouldStop()) {
            $field = (string) $rules->key();

            /** @var Type $type */
            $type = $rules->current();

            $ruleSet = $type->toArray();

            $path = $this->implodeKeys([$parent, $field]);

            if (str_contains($field, '.')) {
                $this->dottedPaths[$path] = true;
            }

            $this->typesByPath[$path] = $type;
            $passes = $this->checkFieldRules($field, $ruleSet['type'], $parent);

            $definition = $ruleSet['definition'] ?? null;
            $hasDefinition = ! empty($definition) || ($type instanceof ArrType && $type->hasDefinition());
            $value = $this->data->get($path);

            if ($hasDefinition && $definition !== null && is_array($value) && ($passes || ! $type instanceof ArrList)) {
                $this->validated[$path] = ValidationAction::BUILD_CONTAINER;

                if (! $this->shouldStop()) {
                    $this->checkDefinition($field, $type, $definition, $parent);
                }
            } elseif ($type instanceof Collection && is_array($value) && ! $this->shouldStop()) {
                $this->checkCollection(new ArrayIterator(), $path);
            }

            $rules->next();
        }
    }

    /** @param Rule[] $rules */
    protected function checkFieldRules(string $field, array $rules, string|int|null $parent): bool
    {
        foreach ($rules as $rule) {
            if (! $this->checkRule($field, $rule, $parent) || ($rule instanceof Requirement && $rule->skip())) {
                return false;
            }
        }

        return true;
    }

    protected function checkDefinition(
        string $field,
        Type $type,
        Arrayable|array $rules,
        string|int|null $parent = null
    ): void {
        $path = $this->implodeKeys([$parent, $field]);

        if ($type instanceof ArrList && $rules instanceof Arrayable) {
            $itemRules = $rules->toArray()['type'];

            foreach ($this->data->get($path) as $index => $item) {
                if ($this->shouldStop()) {
                    break;
                }

                $this->checkFieldRules((string) $index, $itemRules, $path);
            }

            return;
        }

        $rules = new ArrayIterator($rules);

        if ($type instanceof Collection) {
            $this->checkCollection($rules, $path);
        } else {
            $this->checkRules($rules, $path);
        }
    }

    protected function checkRule(string $field, Rule $rule, string|int|null $parent = null): bool
    {
        $field = $this->implodeKeys([$parent, $field]);

        $rule->setField($field)
            ->setData($this->data);

        $passes = $rule->passes();

        if (! $passes) {
            if ($rule instanceof IsDictionary || $rule instanceof IsCollection) {
                $this->invalidContainerTypes[$field] = true;
            }

            $message = $rule->message();

            if ($message === null && ($rule instanceof Optional || $rule instanceof Nullable)) {
                $message = Required::new()->setField($field)->message();
            }

            $this->failing[$field][] = $message;
        }

        $this->validated[$field] ??= ValidationAction::COPY_VALUE;

        return $passes;
    }

    protected function checkCollection(ArrayIterator $rules, string|int|null $parent = null): void
    {
        $items = $parent === null ? $this->data->all() : $this->data->get($parent);
        $hasRules = $rules->count() > 0;

        foreach ($items as $index => $item) {
            if ($this->shouldStop()) {
                break;
            }

            $isArray = is_array($item);

            if ($isArray && ! $hasRules) {
                continue;
            }

            $path = $this->implodeKeys([$parent, (string) $index]);

            if (! $isArray) {
                $this->failing[$path][] = IsArray::new()->setField($path)->message();

                continue;
            }

            $this->validated[$path] = ValidationAction::BUILD_CONTAINER;
            $this->checkRules($rules, $path);
            $rules->rewind();
        }
    }

    protected function implodeKeys(array $keys): string
    {
        return implode('.', array_filter($keys, fn ($key) => ! is_null($key)));
    }
}
