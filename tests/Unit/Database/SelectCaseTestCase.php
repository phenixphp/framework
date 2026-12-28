<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use InvalidArgumentException;
use Phenix\Database\Constants\Driver;
use Phenix\Database\Constants\Operator;
use Phenix\Database\Constants\Order;
use Phenix\Database\QueryGenerator;
use Phenix\Database\SelectCase;
use PHPUnit\Framework\TestCase;

use function Phenix\Database\avg;
use function Phenix\Database\when_equal;
use function Phenix\Database\when_false;
use function Phenix\Database\when_gt;
use function Phenix\Database\when_gte;
use function Phenix\Database\when_lt;
use function Phenix\Database\when_lte;
use function Phenix\Database\when_not_equal;
use function Phenix\Database\when_not_null;
use function Phenix\Database\when_null;
use function Phenix\Database\when_true;

abstract class SelectCaseTestCase extends TestCase
{
    public function testOrderByCaseBindsParameters(): void
    {
        $query = (new QueryGenerator($this->driver()))->table('users')
            ->orderBy(when_null('city', 'country')->defaultResult('city'), Order::ASC);

        [$dml, $params] = $query->get();

        $expected = "SELECT * FROM {$this->wrap('users')} ORDER BY "
            . "(CASE WHEN {$this->wrap('city')} IS NULL THEN {$this->placeholder(1)} "
            . "ELSE {$this->placeholder(2)} END) ASC";

        $this->assertSame($expected, $dml);
        $this->assertSame(['country', 'city'], $params);
    }

    /** @dataProvider comparisonCases */
    public function testCaseComparisonsBindStringOperands(
        string $function,
        array $data,
        string $defaultResult,
        string $operator
    ): void {
        [$column, $value, $result] = $data;

        $case = $this->makeCase($function, $data)
            ->defaultResult($defaultResult)
            ->as('type');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select(['id', 'description', $case])->from('products')->get();

        $expected = "SELECT {$this->wrap('id')}, {$this->wrap('description')}, "
            . "(CASE WHEN {$this->wrap($column)} {$operator} {$value} "
            . "THEN {$this->placeholder(1)} ELSE {$this->placeholder(2)} END) "
            . "AS {$this->wrap('type')} FROM {$this->wrap('products')}";

        $this->assertSame($expected, $dml);
        $this->assertSame([$result, $defaultResult], $params);
    }

    /** @dataProvider logicalCases */
    public function testCaseLogicalComparisonsBindStringOperands(
        string $function,
        array $data,
        string $defaultResult,
        string $operator
    ): void {
        [$column, $result] = $data;

        $case = $this->makeCase($function, $data)
            ->defaultResult($defaultResult)
            ->as('status');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select(['id', 'name', $case])->from('users')->get();

        $expected = "SELECT {$this->wrap('id')}, {$this->wrap('name')}, "
            . "(CASE WHEN {$this->wrap($column)} {$operator} "
            . "THEN {$this->placeholder(1)} ELSE {$this->placeholder(2)} END) "
            . "AS {$this->wrap('status')} FROM {$this->wrap('users')}";

        $this->assertSame($expected, $dml);
        $this->assertSame([$result, $defaultResult], $params);
    }

    public function testCaseMultipleConditionsBindStringOperands(): void
    {
        $date = date('Y-m-d H:i:s');

        $case = when_null('created_at', 'inactive')
            ->whenGreaterThan('created_at', $date, 'new user')
            ->defaultResult('old user')
            ->as('status');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select(['id', 'name', $case])->from('users')->get();

        $expected = "SELECT {$this->wrap('id')}, {$this->wrap('name')}, "
            . "(CASE WHEN {$this->wrap('created_at')} IS NULL THEN {$this->placeholder(1)} "
            . "WHEN {$this->wrap('created_at')} > {$this->placeholder(2)} "
            . "THEN {$this->placeholder(3)} ELSE {$this->placeholder(4)} END) "
            . "AS {$this->wrap('status')} FROM {$this->wrap('users')}";

        $this->assertSame($expected, $dml);
        $this->assertSame(['inactive', $date, 'new user', 'old user'], $params);
    }

    public function testCaseWithoutDefaultBindsStringOperands(): void
    {
        $date = date('Y-m-d H:i:s');

        $case = when_null('created_at', 'inactive')
            ->whenGreaterThan('created_at', $date, 'new user')
            ->as('status');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select(['id', 'name', $case])->from('users')->get();

        $expected = "SELECT {$this->wrap('id')}, {$this->wrap('name')}, "
            . "(CASE WHEN {$this->wrap('created_at')} IS NULL THEN {$this->placeholder(1)} "
            . "WHEN {$this->wrap('created_at')} > {$this->placeholder(2)} "
            . "THEN {$this->placeholder(3)} END) "
            . "AS {$this->wrap('status')} FROM {$this->wrap('users')}";

        $this->assertSame($expected, $dml);
        $this->assertSame(['inactive', $date, 'new user'], $params);
    }

    public function testCaseWithFunctionColumnBindsStringOperands(): void
    {
        $case = when_gte(avg('price'), 4, 'expensive')
            ->defaultResult('cheap')
            ->as('message');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select(['id', 'description', 'price', $case])->from('products')->get();

        $expected = "SELECT {$this->wrap('id')}, {$this->wrap('description')}, "
            . "{$this->wrap('price')}, (CASE WHEN AVG({$this->wrap('price')}) >= 4 "
            . "THEN {$this->placeholder(1)} ELSE {$this->placeholder(2)} END) "
            . "AS {$this->wrap('message')} FROM {$this->wrap('products')}";

        $this->assertSame($expected, $dml);
        $this->assertSame(['expensive', 'cheap'], $params);
    }

    public function testCaseUsesAssociativeSelectKeyAsAlias(): void
    {
        $case = when_equal('status', 'active', 'label');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select(['id', 'type' => $case])->from('users')->get();

        $expected = "SELECT {$this->wrap('id')}, "
            . "(CASE WHEN {$this->wrap('status')} = {$this->placeholder(1)} "
            . "THEN {$this->placeholder(2)} END) AS {$this->wrap('type')} FROM {$this->wrap('users')}";

        $this->assertSame($expected, $dml);
        $this->assertSame(['active', 'label'], $params);
        $this->assertNull($case->alias());
    }

    public function testCaseExplicitAliasWinsOverAssociativeSelectKey(): void
    {
        $case = when_equal('status', 'active', 'label')->as('kind');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select(['id', 'type' => $case])->from('users')->get();

        $expected = "SELECT {$this->wrap('id')}, "
            . "(CASE WHEN {$this->wrap('status')} = {$this->placeholder(1)} "
            . "THEN {$this->placeholder(2)} END) AS {$this->wrap('kind')} FROM {$this->wrap('users')}";

        $this->assertSame($expected, $dml);
        $this->assertSame(['active', 'label'], $params);
    }

    public static function comparisonCases(): array
    {
        return [
            'when_equal' => ['when_equal', ['price', 100, 'expensive'], 'cheap', Operator::EQUAL->value],
            'when_not_equal' => ['when_not_equal', ['price', 100, 'expensive'], 'cheap', Operator::NOT_EQUAL->value],
            'when_gt' => ['when_gt', ['price', 100, 'expensive'], 'cheap', Operator::GREATER_THAN->value],
            'when_gte' => ['when_gte', ['price', 100, 'expensive'], 'cheap', Operator::GREATER_THAN_OR_EQUAL->value],
            'when_lt' => ['when_lt', ['price', 100, 'cheap'], 'expensive', Operator::LESS_THAN->value],
            'when_lte' => ['when_lte', ['price', 100, 'cheap'], 'expensive', Operator::LESS_THAN_OR_EQUAL->value],
        ];
    }

    public static function logicalCases(): array
    {
        return [
            'when_null' => ['when_null', ['created_at', 'inactive'], 'active', Operator::IS_NULL->value],
            'when_not_null' => ['when_not_null', ['created_at', 'active'], 'inactive', Operator::IS_NOT_NULL->value],
            'when_true' => ['when_true', ['is_verified', 'active'], 'inactive', Operator::IS_TRUE->value],
            'when_false' => ['when_false', ['is_verified', 'inactive'], 'active', Operator::IS_FALSE->value],
        ];
    }

    abstract protected function driver(): Driver;

    /**
     * @param array<int, mixed> $data
     */
    private function makeCase(string $function, array $data): SelectCase
    {
        return match ($function) {
            'when_equal' => when_equal(...$data),
            'when_not_equal' => when_not_equal(...$data),
            'when_gt' => when_gt(...$data),
            'when_gte' => when_gte(...$data),
            'when_lt' => when_lt(...$data),
            'when_lte' => when_lte(...$data),
            'when_null' => when_null(...$data),
            'when_not_null' => when_not_null(...$data),
            'when_true' => when_true(...$data),
            'when_false' => when_false(...$data),
            default => throw new InvalidArgumentException("Unknown CASE helper {$function}"),
        };
    }

    private function wrap(string $part): string
    {
        return $this->driver() === Driver::MYSQL ? "`{$part}`" : "\"{$part}\"";
    }

    private function placeholder(int $index): string
    {
        return $this->driver() === Driver::POSTGRESQL ? "\${$index}" : '?';
    }
}
