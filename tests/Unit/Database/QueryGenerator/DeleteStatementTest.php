<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator;

use Amp\Mysql\MysqlResult;
use Amp\Mysql\MysqlStatement;
use Amp\Mysql\MysqlTransaction;
use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryBuilder;
use Phenix\Database\QueryGenerator;
use Tests\TestCase;

class DeleteStatementTest extends TestCase
{
    public function testGeneratesDeleteStatement(): void
    {
        [$dml, $params] = (new QueryGenerator())->table('users')
            ->whereEqual('id', 1)
            ->delete();

        $this->assertSame('DELETE FROM `users` WHERE `id` = ?', $dml);
        $this->assertSame([1], $params);
    }

    public function testGeneratesDeleteStatementWithoutClauses(): void
    {
        [$dml, $params] = (new QueryGenerator())->table('users')->delete();

        $this->assertSame('DELETE FROM `users`', $dml);
        $this->assertSame([], $params);
    }

    /** @dataProvider counts */
    public function testDeleteAffectedRowsReturnsTheMysqlResultCount(int|null $count): void
    {
        $result = $this->createMock(MysqlResult::class);
        $result->expects($this->once())->method('getRowCount')->willReturn($count);

        $statement = $this->createMock(MysqlStatement::class);
        $statement->expects($this->once())->method('execute')->with([42])->willReturn($result);

        $transaction = $this->createMock(MysqlTransaction::class);
        $transaction->expects($this->once())->method('prepare')
            ->with('DELETE FROM `items` WHERE `id` = ?')
            ->willReturn($statement);

        $query = (new QueryBuilder())->setDriver(Driver::MYSQL)->setTransaction($transaction);

        $this->assertSame($count, $query->table('items')->whereEqual('id', 42)->deleteAffectedRows());
    }

    public static function counts(): iterable
    {
        yield 'rows deleted' => [2];
        yield 'no matches' => [0];
        yield 'count unavailable' => [null];
    }
}
