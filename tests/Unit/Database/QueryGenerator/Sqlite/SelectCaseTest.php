<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator\Sqlite;

use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryGenerator;
use Phenix\Database\Value;
use Tests\Unit\Database\SelectCaseTestCase;

use function chr;
use function Phenix\Database\when_null;

class SelectCaseTest extends SelectCaseTestCase
{
    public function testSqliteCaseOperandsAreBoundAsParameters(): void
    {
        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select([
            when_null('created_at', 'inactive')->defaultResult('active')->as('status'),
        ])->from('users')->get();

        $this->assertSame(
            'SELECT (CASE WHEN "created_at" IS NULL THEN ? ELSE ? END) AS "status" FROM "users"',
            $dml
        );
        $this->assertSame(['inactive', 'active'], $params);
    }

    public function testValueFallbackPreservesBackslashes(): void
    {
        $backslash = chr(92);
        $value = "a{$backslash}b'c";

        $this->assertSame(
            "'a{$backslash}b''c'",
            (string) Value::from($value, $this->driver())
        );
    }

    protected function driver(): Driver
    {
        return Driver::SQLITE;
    }
}
