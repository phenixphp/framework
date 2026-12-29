<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator\Postgres;

use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryGenerator;
use Phenix\Database\Subquery;
use Phenix\Database\Value;
use Tests\Unit\Database\SelectCaseTestCase;

use function chr;
use function Phenix\Database\when_equal;

class SelectCaseTest extends SelectCaseTestCase
{
    public function testPostgresCaseParametersAreNumberedBeforeWhereParameters(): void
    {
        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select([
            when_equal('status', 'draft', 'needs?')->defaultResult("it's ok?")->as('label'),
        ])->from('tasks')->whereEqual('tenant_id', 7)->get();

        $this->assertSame(
            'SELECT (CASE WHEN "status" = $1 THEN $2 ELSE $3 END) AS "label" FROM "tasks" '
            . 'WHERE "tenant_id" = $4',
            $dml
        );
        $this->assertSame(['draft', 'needs?', "it's ok?", 7], $params);
    }

    public function testPostgresBindsPlaceholderLookingLiterals(): void
    {
        $case = when_equal('status', 'draft', 'needs?')
            ->defaultResult("it's ok?")
            ->as('label');

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select([$case])->from('tasks')->get();

        $this->assertSame(
            'SELECT (CASE WHEN "status" = $1 THEN $2 ELSE $3 END) AS "label" FROM "tasks"',
            $dml
        );
        $this->assertSame(['draft', 'needs?', "it's ok?"], $params);
    }

    public function testPostgresSubqueryCaseParametersNumberBeforeOuterWhereParameters(): void
    {
        $query = (new QueryGenerator($this->driver()))->select(['id'])
            ->from(function (Subquery $subquery): void {
                $subquery->select([
                    when_equal('status', 'draft', '$1'),
                ])->from('tasks')->whereEqual('tenant_id', 7);
            });

        [$dml, $params] = $query->get();

        $this->assertSame(
            'SELECT "id" FROM (SELECT CASE WHEN "status" = $1 THEN $2 END FROM "tasks" WHERE "tenant_id" = $3)',
            $dml
        );
        $this->assertSame(['draft', '$1', 7], $params);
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
        return Driver::POSTGRESQL;
    }
}
