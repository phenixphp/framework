<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator\Postgres;

use Amp\Postgres\PostgresResult;
use Amp\Postgres\PostgresTransaction;
use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryBuilder;
use Phenix\Database\TransactionContext;
use Tests\TestCase;

class DeleteAffectedRowsTest extends TestCase
{
    /** @dataProvider counts */
    public function testDeleteUsesTheActiveTransaction(int|null $count, bool $explicit): void
    {
        $result = $this->createMock(PostgresResult::class);
        $result->expects($this->once())->method('getRowCount')->willReturn($count);
        $context = $this->createMock(PostgresTransaction::class);
        $query = (new QueryBuilder())->setDriver(Driver::POSTGRESQL);
        $transaction = $context;

        if ($explicit) {
            $context->expects($this->never())->method('execute');
            $transaction = $this->createMock(PostgresTransaction::class);
            $query->setTransaction($transaction);
        }

        $transaction->expects($this->never())->method('prepare');
        $transaction->expects($this->once())->method('execute')
            ->with(
                'DELETE FROM "items" WHERE "id" = $1',
                [42],
            )
            ->willReturn($result);

        TransactionContext::push($context);

        try {
            $this->assertSame($count, $query->table('items')->whereEqual('id', 42)->deleteAffectedRows());
        } finally {
            TransactionContext::pop();
        }
    }

    public static function counts(): iterable
    {
        yield [1, false];
        yield [0, false];
        yield [null, false];
        yield [2, true];
    }
}
