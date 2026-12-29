<?php

declare(strict_types=1);

use Phenix\Database\Alias;
use Phenix\Database\Constants\Driver;
use Phenix\Database\Constants\Lock;
use Phenix\Database\Exceptions\QueryErrorException;
use Phenix\Database\QueryGenerator;
use Phenix\Database\Subquery;

use function Phenix\Database\subquery;

it('generates query to select all columns of table', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->table('users')
        ->get();

    expect($sql)->toBeArray();

    [$dml, $params] = $sql;

    expect($dml)->toBe('SELECT * FROM "users"');
    expect($params)->toBeEmpty();
});

it('generates query to select all columns from table', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->from('users')
        ->get();

    expect($sql)->toBeArray();

    [$dml, $params] = $sql;

    expect($dml)->toBe('SELECT * FROM "users"');
    expect($params)->toBeEmpty();
});

it('generates a query using sql functions', function (string $function, string $column, string $rawFunction) {
    $query = new QueryGenerator(Driver::SQLITE);
    $factory = "Phenix\\Database\\{$function}";

    $sql = $query->table('products')
        ->select([$factory($column)])
        ->get();

    [$dml, $params] = $sql;

    expect($dml)->toBe("SELECT {$rawFunction} FROM \"products\"");
    expect($params)->toBeEmpty();
})->with([
    ['avg', 'price', 'AVG("price")'],
    ['sum', 'price', 'SUM("price")'],
    ['min_of', 'price', 'MIN("price")'],
    ['max_of', 'price', 'MAX("price")'],
    ['count_of', 'id', 'COUNT("id")'],
]);

it('generates a query using sql functions with alias', function (
    string $function,
    string $column,
    string $alias,
    string $rawFunction
) {
    $query = new QueryGenerator(Driver::SQLITE);
    $factory = "Phenix\\Database\\{$function}";

    $sql = $query->table('products')
        ->select([$factory($column)->as($alias)])
        ->get();

    [$dml, $params] = $sql;

    expect($dml)->toBe("SELECT {$rawFunction} FROM \"products\"");
    expect($params)->toBeEmpty();
})->with([
    ['avg', 'price', 'value', 'AVG("price") AS "value"'],
    ['sum', 'price', 'value', 'SUM("price") AS "value"'],
    ['min_of', 'price', 'value', 'MIN("price") AS "value"'],
    ['max_of', 'price', 'value', 'MAX("price") AS "value"'],
    ['count_of', 'id', 'value', 'COUNT("id") AS "value"'],
]);

it('selects field from subquery', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $date = date('Y-m-d');
    $sql = $query->select(['id', 'name', 'email'])
        ->from(function (Subquery $subquery) use ($date) {
            $subquery->from('users')
                ->whereEqual('verified_at', $date);
        })
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT \"id\", \"name\", \"email\" FROM (SELECT * FROM \"users\" WHERE \"verified_at\" = ?)";

    expect($dml)->toBe($expected);
    expect($params)->toBe([$date]);
});


it('generates query using subqueries in column selection', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->select([
            'id',
            'name',
            subquery(['name'])
                ->from('countries')
                ->whereColumn('users.country_id', 'countries.id')
                ->as('country_name')
                ->limit(1),
        ])
        ->from('users')
        ->get();

    [$dml, $params] = $sql;

    $subquery = "SELECT \"name\" FROM \"countries\" WHERE \"users\".\"country_id\" = \"countries\".\"id\" LIMIT 1";
    $expected = "SELECT \"id\", \"name\", ({$subquery}) AS \"country_name\" FROM \"users\"";

    expect($dml)->toBe($expected);
    expect($params)->toBeEmpty();
});

it('throws exception on generate query using subqueries in column selection with limit missing', function () {
    expect(function () {
        $query = new QueryGenerator(Driver::SQLITE);

        $query->select([
                'id',
                'name',
                subquery(['name'])
                    ->from('countries')
                    ->whereColumn('users.country_id', 'countries.id')
                    ->as('country_name'),
            ])
            ->from('users')
            ->get();
    })->toThrow(QueryErrorException::class);
});

it('generates query with column alias', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->select([
            'id',
            Alias::of('name')->as('full_name'),
        ])
        ->from('users')
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT \"id\", \"name\" AS \"full_name\" FROM \"users\"";

    expect($dml)->toBe($expected);
    expect($params)->toBeEmpty();
});

it('generates query with many column alias', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->select([
            'id' => 'model_id',
            'name' => 'full_name',
        ])
        ->from('users')
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT \"id\" AS \"model_id\", \"name\" AS \"full_name\" FROM \"users\"";

    expect($dml)->toBe($expected);
    expect($params)->toBeEmpty();
});

it('counts all records', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->from('products')->count();

    [$dml, $params] = $sql;

    $expected = "SELECT COUNT(*) FROM \"products\"";

    expect($dml)->toBe($expected);
    expect($params)->toBeEmpty();
});

it('generates query to check if record exists', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->from('products')
        ->whereEqual('id', 1)
        ->exists();

    [$dml, $params] = $sql;

    $expected = "SELECT EXISTS"
        . " (SELECT 1 FROM \"products\" WHERE \"id\" = ?) AS \"exists\"";

    expect($dml)->toBe($expected);
    expect($params)->toBe([1]);
});

it('generates query to check if record does not exist', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->from('products')
        ->whereEqual('id', 1)
        ->doesntExist();

    [$dml, $params] = $sql;

    $expected = "SELECT NOT EXISTS"
        . " (SELECT 1 FROM \"products\" WHERE \"id\" = ?) AS \"exists\"";

    expect($dml)->toBe($expected);
    expect($params)->toBe([1]);
});

it('generates query to select first row', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->from('products')
        ->whereEqual('id', 1)
        ->first();

    [$dml, $params] = $sql;

    $expected = "SELECT * FROM \"products\" WHERE \"id\" = ? LIMIT 1";

    expect($dml)->toBe($expected);
    expect($params)->toBe([1]);
});

it('generates query to select all columns of table without column selection', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->table('users')->get();

    expect($sql)->toBeArray();

    [$dml, $params] = $sql;

    expect($dml)->toBe('SELECT * FROM "users"');
    expect($params)->toBeEmpty();
});

it('tries to generate lock using sqlite - locks are ignored', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    expect($query->getDriver())->toBe(Driver::SQLITE);

    $sql = $query->from('tasks')
        ->whereNull('reserved_at')
        ->lockForUpdate()
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT * FROM \"tasks\" WHERE \"reserved_at\" IS NULL";

    expect($dml)->toBe($expected);
    expect($params)->toBe([]);
});

it('tries to generate lock for share using sqlite - locks are ignored', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $sql = $query->from('tasks')
        ->whereNull('reserved_at')
        ->lockForShare()
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT * FROM \"tasks\" WHERE \"reserved_at\" IS NULL";

    expect($dml)->toBe($expected);
    expect($params)->toBe([]);
});

it('tries to generate lock using sqlite with constants - locks are ignored', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    expect($query->getDriver())->toBe(Driver::SQLITE);

    $sql = $query->from('tasks')
        ->whereNull('reserved_at')
        ->lock(Lock::FOR_UPDATE)
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT * FROM \"tasks\" WHERE \"reserved_at\" IS NULL";

    expect($dml)->toBe($expected);
    expect($params)->toBe([]);
});

it('remove locks from query on sqlite', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    $builder = $query->from('tasks')
        ->whereNull('reserved_at')
        ->lock(Lock::FOR_UPDATE)
        ->unlock();

    expect($builder->isLocked())->toBeFalse();

    [$dml, $params] = $builder->get();

    $expected = "SELECT * FROM \"tasks\" WHERE \"reserved_at\" IS NULL";

    expect($dml)->toBe($expected);
    expect($params)->toBe([]);
});

it('tries to generate lock using sqlite', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    expect($query->getDriver())->toBe(Driver::SQLITE);

    $sql = $query->from('tasks')
        ->whereNull('reserved_at')
        ->lockForNoKeyUpdateNoWait()
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT * FROM \"tasks\" WHERE \"reserved_at\" IS NULL";

    expect($dml)->toBe($expected);
    expect($params)->toBe([]);
});

it('tries to generate lock using sqlite with constants', function () {
    $query = new QueryGenerator(Driver::SQLITE);

    expect($query->getDriver())->toBe(Driver::SQLITE);

    $sql = $query->from('tasks')
        ->whereNull('reserved_at')
        ->lock(Lock::FOR_NO_KEY_UPDATE)
        ->get();

    [$dml, $params] = $sql;

    $expected = "SELECT * FROM \"tasks\" WHERE \"reserved_at\" IS NULL";

    expect($dml)->toBe($expected);
    expect($params)->toBe([]);
});
