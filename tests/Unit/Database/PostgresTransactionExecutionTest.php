<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use Amp\Postgres\PostgresResult;
use Amp\Postgres\PostgresTransaction;
use Phenix\Database\QueryBuilder;

use function in_array;

it('executes parameterized queries directly inside PostgreSQL transactions', function (): void {
    $result = $this->createMock(PostgresResult::class);
    $result->expects($this->once())->method('getRowCount')->willReturn(1);

    $transaction = $this->createMock(PostgresTransaction::class);
    $transaction->expects($this->never())->method('prepare');
    $transaction->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('UPDATE'),
            $this->callback(fn (array $params): bool => in_array('updated', $params, true) && in_array(42, $params, true)),
        )
        ->willReturn($result);

    $query = new QueryBuilder();
    $query->setTransaction($transaction);

    expect($query->table('items')->whereEqual('id', 42)->updateAffectedRows(['name' => 'updated']))->toBe(1);
});
