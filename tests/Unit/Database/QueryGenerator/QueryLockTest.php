<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator;

use Amp\Sql\SqlConnection;
use Amp\Sql\SqlStatement;
use League\Uri\Http;
use Phenix\App;
use Phenix\Database\Constants\Connection;
use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryBuilder;
use Phenix\Database\QueryGenerator;
use Phenix\Database\Subquery;
use Phenix\Runtime\Config;
use PHPUnit\Framework\TestCase;
use Tests\Mocks\Database\Result;

use function Phenix\Database\subquery;

class QueryLockTest extends TestCase
{
    public function testClonedQueriesKeepTheirLockAndCanUnlockIndependently(): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->table('users')->lockForUpdate();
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
        $query = (new QueryGenerator(Driver::MYSQL))->table('users')
            ->select(['name'])->whereEqual('team', 7)->lockForUpdate();

        $expected = $query->get();

        [$countSql] = $query->count('id');

        $this->assertStringContainsString('COUNT(', $countSql);

        $this->assertSame($expected, $query->get());
    }

    public function testExistsPreservesTheOriginalQuery(): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->table('users')
            ->select(['name'])->whereEqual('team', 7)->lockForUpdate();

        $expected = $query->get();

        $query->exists();

        $this->assertSame($expected, $query->get());
    }

    public function testMysqlCountRetainsTheExplicitLock(): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->table('users')->whereEqual('team', 7)->lockForUpdate();

        $this->assertSame(['SELECT COUNT(*) FROM `users` WHERE `team` = ? FOR UPDATE', [7]], $query->count());
        $this->assertTrue($query->isLocked());
    }

    public function testInsertFromCallbackCountGeneratesAnAggregateSubquery(): void
    {
        $voidCallbackQuery = (new QueryGenerator(Driver::MYSQL))->table('totals');

        [$dml] = $voidCallbackQuery->insertFrom(function (Subquery $subquery): void {
            $subquery->from('users')->count();
        }, ['total']);

        $this->assertStringContainsString('SELECT COUNT(*) FROM `users`', $dml);
        $this->assertStringNotContainsString('SELECT *', $dml);

        $returnedCallbackQuery = (new QueryGenerator(Driver::MYSQL))->table('totals');

        [$returnedDml] = $returnedCallbackQuery->insertFrom(
            fn (Subquery $subquery): array => $subquery->from('users')->count(),
            ['total']
        );

        $this->assertStringContainsString('SELECT COUNT(*) FROM `users`', $returnedDml);
    }

    public function testFromCallbackCountGeneratesAnAggregateSubquery(): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->select(['id'])
            ->from(function (Subquery $subquery): void {
                $subquery->from('users')->count('id');
            });

        [$dml] = $query->get();

        $this->assertStringContainsString('SELECT COUNT(`id`) FROM `users`', $dml);
        $this->assertStringNotContainsString('SELECT *', $dml);
    }

    public function testFromCallbackExistsGeneratesAnExistsSubquery(): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->select(['id'])
            ->from(function (Subquery $subquery): void {
                $subquery->from('users')->whereEqual('team', 7)->exists();
            });

        [$dml, $params] = $query->get();

        $this->assertStringContainsString('EXISTS (SELECT 1 FROM `users` WHERE `team` = ?)', $dml);
        $this->assertSame([7], $params);
    }

    public function testStandaloneSubqueryCountPreservesAggregateWhenEmbedded(): void
    {
        $subquery = Subquery::make()->from('users')->as('totals');

        $subquery->count();

        $query = (new QueryGenerator(Driver::MYSQL))->select(['id'])->from($subquery);

        [$dml] = $query->get();

        $this->assertStringContainsString('(SELECT COUNT(*) FROM `users`) AS `totals`', $dml);
        $this->assertStringNotContainsString('SELECT *', $dml);
    }

    public function testSubqueryHelperCountPreservesAggregateWhenEmbedded(): void
    {
        $subquery = subquery(['*'])->from('users')->as('totals');

        $subquery->count();

        $query = (new QueryGenerator(Driver::MYSQL))->select(['id'])->from($subquery);

        [$dml] = $query->get();

        $this->assertStringContainsString('(SELECT COUNT(*) FROM `users`) AS `totals`', $dml);
        $this->assertStringNotContainsString('SELECT *', $dml);
    }

    public function testStandaloneSubqueryExistsPreservesAggregateWhenEmbedded(): void
    {
        $subquery = Subquery::make()->from('users')->whereEqual('team', 7)->as('totals');

        $subquery->exists();

        $query = (new QueryGenerator(Driver::MYSQL))->select(['id'])->from($subquery);

        [$dml, $params] = $query->get();

        $this->assertStringContainsString('EXISTS (SELECT 1 FROM `users` WHERE `team` = ?)', $dml);
        $this->assertSame([7], $params);
    }

    /** @dataProvider mysqlLockVariants */
    public function testMysqlSupportsNoWaitAndShareSkipLockedLocks(string $method, string $lock): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->table('users');

        $query->{$method}();

        $this->assertTrue($query->isLocked());
        $this->assertStringEndsWith($lock, $query->get()[0]);
    }

    public static function mysqlLockVariants(): array
    {
        return [
            'update nowait' => ['lockForUpdateNoWait', 'FOR UPDATE NOWAIT'],
            'share nowait' => ['lockForShareNoWait', 'FOR SHARE NOWAIT'],
            'share skip locked' => ['lockForShareSkipLocked', 'FOR SHARE SKIP LOCKED'],
        ];
    }

    public function testPaginationOnlyLocksThePageQuery(): void
    {
        $count = $this->createMock(SqlStatement::class);
        $count->method('execute')->willReturn(new Result([['COUNT(*)' => 1]]));
        $page = $this->createMock(SqlStatement::class);
        $page->method('execute')->willReturn(new Result([['id' => 1]]));

        $sql = [];
        $connection = $this->createMock(SqlConnection::class);
        $connection->expects($this->exactly(2))->method('prepare')
            ->willReturnCallback(function (string $query) use (&$sql, $count, $page): SqlStatement {
                $sql[] = $query;

                return str_contains($query, 'COUNT(*)') ? $count : $page;
            });

        $app = new App(__DIR__);
        $app->register(Config::class, new Config(['database' => ['default' => 'mysql']]));
        $app->register(Connection::default(), $connection);

        $query = (new QueryBuilder())->table('users')->lockForUpdate();
        $query->paginate(Http::new('https://example.com/users'));

        $this->assertStringContainsString('COUNT(*)', $sql[0]);
        $this->assertStringNotContainsString('FOR UPDATE', $sql[0]);
        $this->assertStringEndsWith('FOR UPDATE', $sql[1]);
        $this->assertTrue($query->isLocked());
    }
}
