<?php

declare(strict_types=1);

namespace Phenix\Database;

use Phenix\Database\Concerns\HasDriver;
use Phenix\Database\Constants\Operator;
use Phenix\Database\Constants\SqlMark;
use Phenix\Database\Contracts\RawValue;
use Phenix\Database\Dialects\SqlData;
use Phenix\Util\Arr;
use Stringable;

use function is_int;

class SelectCase implements Stringable
{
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

    protected function build(bool $parameterized): SqlData
    {
        $params = [];

        $cases = array_map(
            function (array $case) use ($parameterized, &$params): string {
                return $this->compileCase($case, $parameterized, $params);
            },
            $this->cases
        );

        if (isset($this->default)) {
            $cases[] = 'ELSE ' . $this->renderOperand($this->default, $parameterized, $params);
        }

        $cases[] = 'END';

        $dml = 'CASE ' . Arr::implodeDeeply($cases, ' ');

        if (isset($this->alias)) {
            $alias = Wrapper::of($this->getDriver(), $this->alias);

            $dml = "({$dml}) AS {$alias}";
        }

        return new SqlData($dml, $params);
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

    /**
     * @param array<int, mixed> $params
     */
    protected function compileCase(array $case, bool $parameterized, array &$params): string
    {
        $column = $this->compileColumn($case[1]);
        $operator = $case[2] instanceof Operator ? $case[2]->value : (string) $case[2];

        if (($case[3] ?? null) === 'THEN') {
            return "WHEN {$column} {$operator} THEN "
                . $this->renderOperand($case[4], $parameterized, $params);
        }

        return "WHEN {$column} {$operator} " . $this->renderOperand($case[3], $parameterized, $params)
            . " THEN " . $this->renderOperand($case[5], $parameterized, $params);
    }

    protected function compileColumn(Funct|string $column): string
    {
        if ($column instanceof Funct) {
            return (string) $column->setDriver($this->getDriver());
        }

        return Wrapper::column($this->getDriver(), $column);
    }

    /**
     * @param array<int, mixed> $params
     */
    protected function renderOperand(RawValue|string|int $value, bool $parameterized, array &$params): string
    {
        if ($value instanceof RawValue || is_int($value)) {
            return (string) $value;
        }

        if ($parameterized) {
            $params[] = $value;

            return SqlMark::Placeholder->value;
        }

        $driver = isset($this->driver) ? $this->driver : null;

        return (string) Value::from($value, $driver);
    }
}
