<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator\Sqlite;

use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryGenerator;
use PHPUnit\Framework\TestCase;

class QueryLockTest extends TestCase
{
    public function testClonedQueriesIgnoreRowLocks(): void
    {
        $query = (new QueryGenerator(Driver::SQLITE))->table('users')->lockForUpdate();
        $clone = clone $query;

        $this->assertFalse($clone->isLocked());
        [$sql] = $clone->get();

        $this->assertStringNotContainsString('FOR UPDATE', $sql);

        $this->assertFalse($clone->unlock()->isLocked());
        [$sql] = $clone->get();
        $this->assertStringNotContainsString('FOR UPDATE', $sql);
        $this->assertFalse($query->isLocked());
    }

    public function testCountPreservesTheOriginalQuery(): void
    {
        $query = (new QueryGenerator(Driver::SQLITE))->table('users')
            ->select(['name'])->whereEqual('team', 7);

        $expected = $query->get();

        [$countSql] = $query->count('id');

        $this->assertStringContainsString('COUNT(', $countSql);

        $this->assertSame($expected, $query->get());
    }

    public function testExistsPreservesTheOriginalQuery(): void
    {
        $query = (new QueryGenerator(Driver::SQLITE))->table('users')
            ->select(['name'])->whereEqual('team', 7);

        $expected = $query->get();

        $query->exists();

        $this->assertSame($expected, $query->get());
    }
}
