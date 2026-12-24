<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use Amp\Sql\SqlConnection;
use Amp\Sql\SqlStatement;
use League\Uri\Http;
use Phenix\App;
use Phenix\Database\Constants\Connection;
use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryBuilder;
use Phenix\Database\QueryGenerator;
use Phenix\Runtime\Config;
use PHPUnit\Framework\TestCase;
use Tests\Mocks\Database\Result;

class QueryLockTest extends TestCase
{
    /** @dataProvider drivers */
    public function testClonedQueriesKeepTheirLockAndCanUnlockIndependently(Driver $driver, string|null $lock): void
    {
        $query = (new QueryGenerator($driver))->table('users')->lockForUpdate();
        $clone = clone $query;

        $this->assertSame($lock !== null, $clone->isLocked());
        [$sql] = $clone->get();

        if ($lock !== null) {
            $this->assertStringEndsWith($lock, $sql);
        } else {
            $this->assertStringNotContainsString('FOR UPDATE', $sql);
        }

        $this->assertFalse($clone->unlock()->isLocked());
        [$sql] = $clone->get();
        $this->assertStringNotContainsString('FOR UPDATE', $sql);
        $this->assertSame($lock !== null, $query->isLocked());
    }

    public static function drivers(): array
    {
        return [
            'mysql' => [Driver::MYSQL, 'FOR UPDATE'],
            'postgresql' => [Driver::POSTGRESQL, 'FOR UPDATE'],
            'sqlite' => [Driver::SQLITE, null],
        ];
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

    public function testMysqlCountRetainsTheExplicitLock(): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->table('users')->whereEqual('team', 7)->lockForUpdate();

        $this->assertSame(['SELECT COUNT(*) FROM `users` WHERE `team` = ? FOR UPDATE', [7]], (clone $query)->count());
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
