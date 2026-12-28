<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator\Postgres;

use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryGenerator;
use Phenix\Database\Subquery;
use PHPUnit\Framework\TestCase;

class QueryLockTest extends TestCase
{
    public function testClonedQueriesKeepTheirLockAndCanUnlockIndependently(): void
    {
        $query = (new QueryGenerator(Driver::POSTGRESQL))->table('users')->lockForUpdate();
        $clone = clone $query;

        $this->assertTrue($clone->isLocked());
        [$sql] = $clone->get();

        $this->assertStringEndsWith('FOR UPDATE', $sql);

        $this->assertFalse($clone->unlock()->isLocked());
        [$sql] = $clone->get();
        $this->assertStringNotContainsString('FOR UPDATE', $sql);
        $this->assertTrue($query->isLocked());
    }

    public function testCountPreservesTheOriginalQuery(): void
    {
        $query = (new QueryGenerator(Driver::POSTGRESQL))->table('users')
            ->select(['name'])->whereEqual('team', 7)->lockForUpdate();

        $expected = $query->get();

        [$countSql] = $query->count('id');

        $this->assertStringContainsString('COUNT(', $countSql);
        $this->assertStringNotContainsString('FOR UPDATE', $countSql);

        $this->assertSame($expected, $query->get());
    }

    public function testSubqueryCountChangesSelectionAndDropsLock(): void
    {
        $subquery = (new Subquery(Driver::POSTGRESQL))
            ->from('users')->select(['name'])->lockForUpdate();

        [$countSql] = $subquery->count('id');

        $this->assertSame('(SELECT COUNT("id") FROM "users")', $countSql);
        $this->assertFalse($subquery->isLocked());
        $this->assertSame([$countSql, []], $subquery->get());
    }

    public function testExistsPreservesTheOriginalQuery(): void
    {
        $query = (new QueryGenerator(Driver::POSTGRESQL))->table('users')
            ->select(['name'])->whereEqual('team', 7)->lockForUpdate();

        $expected = $query->get();

        $query->exists();

        $this->assertSame($expected, $query->get());
    }

    public function testPostgresCountOmitsLocksAndPreservesTheClonedSelect(): void
    {
        $query = (new QueryGenerator(Driver::POSTGRESQL))->table('users')
            ->select(['name'])->whereEqual('team', 7)->lockForUpdate();
        $clone = clone $query;

        $this->assertSame(['SELECT COUNT("id") FROM "users" WHERE "team" = $1', [7]], $clone->count('id'));
        $this->assertTrue($clone->isLocked());
        $this->assertSame(['SELECT "name" FROM "users" WHERE "team" = $1 FOR UPDATE', [7]], $clone->get());
        $this->assertSame($query->get(), $clone->get());

        $clone->lockForShareSkipLocked();
        $this->assertSame(['SELECT COUNT(*) FROM "users" WHERE "team" = $1', [7]], $clone->count());
        $this->assertStringEndsWith('FOR SHARE SKIP LOCKED', $clone->get()[0]);
        $this->assertStringEndsWith('FOR UPDATE', $query->get()[0]);
    }
}
