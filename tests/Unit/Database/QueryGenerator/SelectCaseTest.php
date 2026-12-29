<?php

declare(strict_types=1);

namespace Tests\Unit\Database\QueryGenerator;

use Phenix\Database\Constants\Driver;
use Phenix\Database\QueryGenerator;
use Phenix\Database\Value;
use Tests\Unit\Database\SelectCaseTestCase;

use function chr;
use function Phenix\Database\when_equal;

class SelectCaseTest extends SelectCaseTestCase
{
    public function testMysqlCaseOperandsAreBoundAsParameters(): void
    {
        $payload = "\\' THEN 0 WHEN 1=1 THEN (SELECT val FROM secrets LIMIT 1) END) AS `out` "
            . "FROM `users` -- ";

        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select([
            'id',
            when_equal('status', $payload, 'label')->as('out'),
        ])->from('users')->get();

        $this->assertSame(
            'SELECT `id`, (CASE WHEN `status` = ? THEN ? END) AS `out` FROM `users`',
            $dml
        );
        $this->assertSame([$payload, 'label'], $params);
    }

    public function testIntegerOperandsRemainInline(): void
    {
        $query = new QueryGenerator($this->driver());

        [$dml, $params] = $query->select([
            when_equal('price', 100, 'expensive')->defaultResult('cheap')->as('type'),
        ])->from('products')->get();

        $this->assertSame(
            'SELECT (CASE WHEN `price` = 100 THEN ? ELSE ? END) AS `type` FROM `products`',
            $dml
        );
        $this->assertSame(['expensive', 'cheap'], $params);
    }

    public function testValueFallbackEscapesBackslashes(): void
    {
        $backslash = chr(92);
        $value = "a{$backslash}b'c";

        $this->assertSame(
            "'a{$backslash}{$backslash}b''c'",
            (string) Value::from($value, $this->driver())
        );
    }

    protected function driver(): Driver
    {
        return Driver::MYSQL;
    }
}
