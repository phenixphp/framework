<?php

declare(strict_types=1);

namespace Tests\Unit\Validation;

use Amp\Sql\SqlConnection;
use Amp\Sql\SqlStatement;
use Amp\Sql\SqlTransaction;
use Phenix\App;
use Phenix\Database\Constants\Connection;
use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryBuilder;
use Phenix\Runtime\Config;
use Phenix\Validation\Types\Str;
use Phenix\Validation\Validator;
use PHPUnit\Framework\TestCase;
use Tests\Mocks\Database\Result;

class DatabaseRuleTest extends TestCase
{
    /** @dataProvider databaseRules */
    public function testRepeatedValidationUsesOnlyCurrentValueAndScope(string $method, int $result): void
    {
        $bindings = [];
        $statement = $this->createMock(SqlStatement::class);
        $statement->expects($this->exactly(2))->method('execute')
            ->willReturnCallback(function (array $params) use (&$bindings, $result): Result {
                $bindings[] = array_values($params);

                return new Result([['result' => $result]]);
            });

        $connection = $this->createMock(SqlConnection::class);
        $connection->method('prepare')->willReturn($statement);
        $app = new App(__DIR__);
        $app->register(Config::class, new Config(['database' => ['default' => 'mysql']]));
        $app->register(Connection::default(), $connection);

        $rule = Str::required()->{$method}('users', 'name', static fn (QueryBuilder $query) => $query->whereEqual('team', 7));
        $validator = new Validator(['name' => 'Ana'], ['name' => $rule]);

        $this->assertTrue($validator->passes());
        $this->assertTrue($validator->setData(['name' => 'Bob'])->passes());
        $this->assertSame([[7, 'Ana'], [7, 'Bob']], $bindings);
    }

    public static function databaseRules(): array
    {
        return [
            'exists' => ['exists', 1],
            'unique' => ['unique', 0],
        ];
    }

    /** @dataProvider lockModes */
    public function testUniqueUsesDriverSpecificCountLocks(Driver $driver, string $method, string|null $lock): void
    {
        $sql = [];
        $bindings = [];
        $statement = $this->createMock(SqlStatement::class);
        $statement->expects($this->exactly(3))->method('execute')
            ->willReturnCallback(function (array $params) use (&$bindings): Result {
                $bindings[] = array_values($params);

                return new Result([['result' => 0]]);
            });

        $transaction = $this->createMock(SqlTransaction::class);
        $transaction->expects($this->exactly(3))->method('prepare')
            ->willReturnCallback(function (string $query) use (&$sql, $statement): SqlStatement {
                $sql[] = $query;

                return $statement;
            });

        $connection = $this->createMock(SqlConnection::class);
        $connection->expects($this->never())->method('prepare');
        $app = new App(__DIR__);
        $app->register(Config::class, new Config(['database' => ['default' => $driver->value]]));
        $app->register(Connection::default(), $connection);

        $original = null;
        $rule = Str::required()->unique('users', 'name', static function (QueryBuilder $query) use ($method, $transaction, &$original): void {
            $query->setTransaction($transaction)->whereEqual('team', 7)->{$method}();
            $original = $query;
        });
        $validator = new Validator(['name' => 'Ana'], ['name' => $rule]);

        $this->assertTrue($validator->passes());
        $this->assertTrue($validator->setData(['name' => 'Bob'])->passes());
        $this->assertInstanceOf(QueryBuilder::class, $original);
        $this->assertTrue($original->isLocked());
        $clone = clone $original;
        $this->assertTrue($clone->isLocked());
        $this->assertFalse($clone->unlock()->isLocked());
        $this->assertTrue($original->isLocked());
        $this->assertSame(0, $original->count());
        $this->assertTrue($original->isLocked());

        $this->assertSame([[7, 'Ana'], [7, 'Bob'], [7]], $bindings);

        foreach ($sql as $query) {
            $this->assertStringContainsString('COUNT(*)', $query);

            if ($lock === null) {
                $this->assertStringNotContainsString(' FOR ', $query);
            } else {
                $this->assertStringEndsWith($lock, $query);
            }
        }
    }

    public static function lockModes(): array
    {
        return [
            'mysql update' => [Driver::MYSQL, 'lockForUpdate', 'FOR UPDATE'],
            'mysql share' => [Driver::MYSQL, 'lockForShare', 'FOR SHARE'],
            'postgresql update' => [Driver::POSTGRESQL, 'lockForUpdate', null],
            'postgresql share' => [Driver::POSTGRESQL, 'lockForShare', null],
        ];
    }
}
