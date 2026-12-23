<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator\Sqlite;

use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryBuilder;
use Phenix\Sqlite\Contracts\SqliteStatement;
use Phenix\Sqlite\Contracts\SqliteTransaction;
use Phenix\Sqlite\Internal\SqliteConnectionResult;
use Tests\TestCase;

class DeleteAffectedRowsTest extends TestCase
{
    /** @dataProvider counts */
    public function testDeleteAffectedRowsReturnsTheSqliteResultCount(int $count): void
    {
        $statement = $this->createMock(SqliteStatement::class);
        $statement->expects($this->once())->method('execute')
            ->with([42])
            ->willReturn(new SqliteConnectionResult(affectedRows: $count));

        $transaction = $this->createMock(SqliteTransaction::class);
        $transaction->expects($this->once())->method('prepare')
            ->with('DELETE FROM "items" WHERE "id" = ?')
            ->willReturn($statement);

        $query = (new QueryBuilder())->setDriver(Driver::SQLITE)->setTransaction($transaction);

        $this->assertSame($count, $query->table('items')->whereEqual('id', 42)->deleteAffectedRows());
    }

    public static function counts(): iterable
    {
        yield 'rows deleted' => [2];
        yield 'no matches' => [0];
    }
}
