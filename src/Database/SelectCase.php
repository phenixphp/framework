<?php

declare(strict_types=1);

namespace Phenix\Database;

use Phenix\Database\Concerns\HasDriver;
use Phenix\Database\Concerns\Query\CompilesSelectCase;
use Phenix\Database\Constants\Operator;
use Phenix\Database\Contracts\RawValue;
use Phenix\Database\Dialects\SqlData;
use Stringable;

class SelectCase implements Stringable
{
    use CompilesSelectCase;
    use HasDriver;

    protected array $cases;

    protected RawValue|string|int $default;

    protected string $alias;

    public function __construct()
    {
        $this->cases = [];
    }

    public function whenEqual(Funct|string $column, RawValue|string|int $value, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::EQUAL,
            $result,
            $value
        );

        return $this;
    }

    public function whenNotEqual(Funct|string $column, RawValue|string|int $value, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::NOT_EQUAL,
            $result,
            $value
        );

        return $this;
    }

    public function whenGreaterThan(Funct|string $column, RawValue|string|int $value, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::GREATER_THAN,
            $result,
            $value
        );

        return $this;
    }

    public function whenGreaterThanOrEqual(
        Funct|string $column,
        RawValue|string|int $value,
        RawValue|string|int $result
    ): self {
        $this->pushCase(
            $column,
            Operator::GREATER_THAN_OR_EQUAL,
            $result,
            $value
        );

        return $this;
    }

    public function whenLessThan(Funct|string $column, RawValue|string|int $value, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::LESS_THAN,
            $result,
            $value
        );

        return $this;
    }

    public function whenLessThanOrEqual(Funct|string $column, RawValue|string|int $value, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::LESS_THAN_OR_EQUAL,
            $result,
            $value
        );

        return $this;
    }

    public function whenNull(string $column, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::IS_NULL,
            $result
        );

        return $this;
    }

    public function whenNotNull(string $column, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::IS_NOT_NULL,
            $result
        );

        return $this;
    }

    public function whenTrue(string $column, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::IS_TRUE,
            $result
        );

        return $this;
    }

    public function whenFalse(string $column, RawValue|string|int $result): self
    {
        $this->pushCase(
            $column,
            Operator::IS_FALSE,
            $result
        );

        return $this;
    }

    public function defaultResult(RawValue|string|int $value): self
    {
        $this->default = $value;

        return $this;
    }

    public function as(string $alias): self
    {
        $this->alias = $alias;

        return $this;
    }

    public function alias(): string|null
    {
        $alias = isset($this->alias) ? $this->alias : null;

        return $alias;
    }

    public function compile(): SqlData
    {
        return $this->build(true);
    }

    public function __toString(): string
    {
        return $this->build(false)->sql;
    }

    protected function pushCase(
        Funct|string $column,
        Operator $operators,
        RawValue|string|int $result,
        RawValue|string|int|null $value = null
    ): void {
        $condition = array_filter([$column, $operators, $value], static fn (mixed $item): bool => $item !== null);

        $this->cases[] = ['WHEN', ...$condition, 'THEN', $result];
    }
}
