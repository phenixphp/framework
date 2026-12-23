<?php

declare(strict_types=1);

namespace Tests\Unit\Validation;

use Amp\Sql\SqlConnection;
use Amp\Sql\SqlStatement;
use Phenix\App;
use Phenix\Database\Constants\Connection;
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
}
