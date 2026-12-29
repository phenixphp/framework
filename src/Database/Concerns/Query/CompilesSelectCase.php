<?php

declare(strict_types=1);

namespace Phenix\Database\Concerns\Query;

use Phenix\Database\Constants\Operator;
use Phenix\Database\Constants\SqlMark;
use Phenix\Database\Contracts\RawValue;
use Phenix\Database\Dialects\SqlData;
use Phenix\Database\Funct;
use Phenix\Database\Value;
use Phenix\Database\Wrapper;
use Phenix\Util\Arr;

use function is_int;

trait CompilesSelectCase
{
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
