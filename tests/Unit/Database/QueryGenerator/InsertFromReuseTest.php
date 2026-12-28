<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator;

use Amp\Sql\SqlConnection;
use Amp\Sql\SqlQueryError;
use Amp\Sql\SqlStatement;
use Phenix\App;
use Phenix\Database\Constants\Connection;
use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryBuilder;
use Phenix\Database\QueryGenerator;
use Phenix\Database\Subquery;
use Phenix\Runtime\Config;
use PHPUnit\Framework\TestCase;
use Tests\Mocks\Database\Result;

use function Phenix\Database\when_equal;

class InsertFromReuseTest extends TestCase
{
    public function testSecondInsertFromOnReusedGeneratorReplacesPreviousCaseArguments(): void
    {
        $query = (new QueryGenerator(Driver::MYSQL))->table('users_backup');

        [$firstDml, $firstParams] = $query->insertFrom(
            function (Subquery $subquery): void {
                $subquery->from('users')
                    ->select(['id', when_equal('status', 'active', 'label')->as('label')]);
            },
            ['id', 'label']
        );

        $this->assertSame(
            'INSERT INTO `users_backup` (`id`, `label`) '
            . 'SELECT `id`, (CASE WHEN `status` = ? THEN ? END) AS `label` FROM `users`',
            $firstDml
        );
        $this->assertSame(['active', 'label'], $firstParams);

        [$secondDml, $secondParams] = $query->insertFrom(
            function (Subquery $subquery): void {
                $subquery->from('users')
                    ->select(['id', when_equal('status', 'inactive', 'other')->as('label')]);
            },
            ['id', 'label']
        );

        $this->assertSame(
            'INSERT INTO `users_backup` (`id`, `label`) '
            . 'SELECT `id`, (CASE WHEN `status` = ? THEN ? END) AS `label` FROM `users`',
            $secondDml
        );

        $this->assertSame(['inactive', 'other'], $secondParams);
    }

    public function testRetriedInsertFromOnReusedBuilderReplacesPreviousCaseArguments(): void
    {
        $executedParams = null;
        $preparedSql = [];

        $statement = $this->createMock(SqlStatement::class);

        $statement->method('execute')
            ->willReturnCallback(function (array $params) use (&$executedParams): Result {
                $executedParams = $params;

                return new Result([]);
            });

        $calls = 0;

        $connection = $this->createMock(SqlConnection::class);

        $connection->method('prepare')
            ->willReturnCallback(function (string $sql) use (&$calls, &$preparedSql, $statement): SqlStatement {
                $calls++;
                $preparedSql[] = $sql;

                if ($calls === 1) {
                    throw new SqlQueryError('Insert from subquery failed');
                }

                return $statement;
            });

        $app = new App(__DIR__);
        $app->register(Config::class, new Config(['database' => ['default' => 'mysql']]));
        $app->register(Connection::default(), $connection);

        $query = (new QueryBuilder())->table('users_backup');

        $insertFrom = function (Subquery $subquery): void {
            $subquery->from('users')
                ->select(['id', when_equal('status', 'inactive', 'other')->as('label')]);
        };

        $this->assertFalse($query->insertFrom($insertFrom, ['id', 'label']));

        $this->assertTrue($query->insertFrom($insertFrom, ['id', 'label']));

        $this->assertStringContainsString('CASE WHEN `status` = ?', $preparedSql[1]);
        $this->assertSame(['inactive', 'other'], $executedParams);
    }
}
