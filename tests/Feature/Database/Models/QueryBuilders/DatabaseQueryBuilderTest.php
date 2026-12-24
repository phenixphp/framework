<?php

declare(strict_types=1);

namespace Tests\Feature\Database\Models\QueryBuilders;

use Phenix\Database\Constants\Connection;
use Phenix\Database\Models\QueryBuilders\DatabaseQueryBuilder;
use Tests\Feature\Database\Models\User;
use Tests\Mocks\Database\MysqlConnectionPool;
use Tests\TestCase;

class DatabaseQueryBuilderTest extends TestCase
{
    public function testSetsCustomConnectionForDatabaseQueryBuilder(): void
    {
        $data = [
            ['id' => 1, 'name' => 'John Doe'],
        ];

        $this->app->swap(Connection::name('mysql'), MysqlConnectionPool::fake($data));

        $queryBuilder = new DatabaseQueryBuilder();
        $queryBuilder->connection('mysql');
        $queryBuilder->setModel(new User());

        $result = $queryBuilder->get()->toArray();

        $this->assertSame($data[0]['id'], $result[0]['id']);
    }

    public function testClonedModelQueryBuilderPreservesItsLock(): void
    {
        $connection = $this->createMock(MysqlConnectionPool::class);

        $this->app->swap(Connection::name('mysql'), $connection);

        $queryBuilder = new DatabaseQueryBuilder();
        $queryBuilder->connection('mysql');
        $queryBuilder->lockForUpdate();

        $cloned = clone $queryBuilder;

        $this->assertInstanceOf(DatabaseQueryBuilder::class, $cloned);
        $this->assertTrue($cloned->isLocked());
        $this->assertFalse($cloned->unlock()->isLocked());
        $this->assertTrue($queryBuilder->isLocked());
    }
}
