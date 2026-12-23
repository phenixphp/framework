<?php

declare(strict_types=1);

namespace Phenix\Database;

use Amp\Sql\SqlConnection;
use Amp\Sql\SqlQueryError;
use Amp\Sql\SqlTransactionError;
use Closure;
use League\Uri\Components\Query;
use League\Uri\Http;
use Phenix\App;
use Phenix\Data\Collection;
use Phenix\Database\Concerns\Query\HasRawQueries;
use Phenix\Database\Concerns\Query\HasTransaction;
use Phenix\Database\Constants\Action;
use Phenix\Database\Constants\Connection;
use Phenix\Database\Constants\Driver;
use Phenix\Database\Constants\SqlMode;

use function is_string;

class QueryBuilder extends QueryBase
{
    use HasRawQueries;
    use HasTransaction;

    protected SqlConnection $connection;

    public function __construct()
    {
        parent::__construct();

        $this->connection = App::make(Connection::default());

        $this->resolveDriver($this->connection);
    }

    public function __clone(): void
    {
        $connection = $this->connection;
        $transaction = $this->transaction;

        parent::__clone();

        $this->connection = $connection;
        $this->transaction = $transaction;
        $this->isLocked = false;
    }

    public function connection(SqlConnection|string $connection): self
    {
        if (is_string($connection)) {
            $connection = App::make(Connection::name($connection));
        }

        $this->connection = $connection;

        $this->resolveDriver($this->connection);

        return $this;
    }

    public function getConnection(): SqlConnection
    {
        return $this->connection;
    }

    public function count(string $column = '*'): int
    {
        $this->ast->action = Action::SELECT;

        [$dml, $params] = parent::count($column);

        /** @var array<string, int> $count */
        $count = $this->exec($dml, $params)->fetchRow();

        return array_values($count)[0];
    }

    public function exists(): bool
    {
        $this->ast->action = Action::EXISTS;

        [$dml, $params] = parent::exists();

        $results = $this->exec($dml, $params)->fetchRow();

        return (bool) array_values($results)[0];
    }

    public function doesntExist(): bool
    {
        return ! $this->exists();
    }

    public function paginate(Http $uri,  int $defaultPage = 1, int $defaultPerPage = 15): Paginator
    {
        $this->ast->action = Action::SELECT;

        $query = Query::fromUri($uri);

        $currentPage = filter_var($query->get('page') ?? $defaultPage, FILTER_SANITIZE_NUMBER_INT);
        $currentPage = $currentPage === false ? $defaultPage : $currentPage;

        $perPage = filter_var($query->get('per_page') ?? $defaultPerPage, FILTER_SANITIZE_NUMBER_INT);
        $perPage = $perPage === false ? $defaultPerPage : $perPage;

        $countQuery = clone $this;

        $total = $countQuery->count();

        $data = $this->page((int) $currentPage, (int) $perPage)->get();

        return new Paginator($uri, $data, (int) $total, (int) $currentPage, (int) $perPage);
    }

    public function insert(array $data): bool
    {
        [$dml, $params] = parent::insert($data);

        try {
            $this->exec($dml, $params);

            return true;
        } catch (SqlQueryError|SqlTransactionError $e) {
            report($e);

            return false;
        }
    }

    public function insertOrIgnore(array $values): bool
    {
        $this->ast->ignore = true;

        return $this->insert($values);
    }

    public function insertFrom(Closure $subquery, array $columns, bool $ignore = false): bool
    {
        $builder = new Subquery($this->driver);
        $builder->selectAllColumns();

        $subquery($builder);

        [$dml, $arguments] = $builder->toSql(SqlMode::Raw);

        $this->ast->rawStatement = trim($dml, '()');

        $this->addArguments($arguments);

        $this->ast->action = Action::INSERT;

        $this->ast->ignore = $ignore;

        $this->ast->columns = $columns;

        try {
            [$dml, $params] = $this->toSql();

            $this->exec($dml, $params);

            return true;
        } catch (SqlQueryError|SqlTransactionError $e) {
            report($e);

            return false;
        }
    }

    public function insertGetId(array $data, string $columns = 'id'): int|string|false|null
    {
        $this->returning((array) $columns);

        try {
            [$dml, $params] = parent::insert($data);
            $result = $this->exec($dml, $params);

            if (method_exists($result, 'getLastInsertId') && $this->driver !== Driver::POSTGRESQL) {
                return $result->getLastInsertId();
            }

            $row = $result->fetchRow();
            $row ??= [];

            return array_values($row)[0] ?? null;
        } catch (SqlQueryError|SqlTransactionError $e) {
            report($e);

            return false;
        }
    }

    public function update(array $values): bool
    {
        [$dml, $params] = parent::update($values);

        try {
            $this->exec($dml, $params);

            return true;
        } catch (SqlQueryError|SqlTransactionError $e) {
            report($e);

            return false;
        }
    }

    /**
     * @internal
     * @throws SqlQueryError|SqlTransactionError
     * @return int|null The number of affected rows, or null if the result cannot report it.
     */
    public function updateAffectedRows(array $values): int|null
    {
        [$dml, $params] = parent::update($values);

        return $this->exec($dml, $params)->getRowCount();
    }

    /**
     * Update records and return updated data (PostgreSQL, SQLite 3.35+)
     *
     * @param array<string, mixed> $values
     * @param array<int, string> $columns
     * @return Collection<array<string, mixed>>
     */
    public function updateReturning(array $values, array $columns = ['*']): Collection
    {
        $this->ast->returning = array_unique($columns);

        [$dml, $params] = parent::update($values);

        try {
            $result = $this->exec($dml, $params);

            $collection = new Collection('array');

            foreach ($result as $row) {
                $collection->add($row);
            }

            return $collection;
        } catch (SqlQueryError|SqlTransactionError $e) {
            report($e);

            return new Collection('array');
        }
    }

    public function upsert(array $values, array $columns): bool
    {
        $this->ast->action = Action::INSERT;

        $this->ast->uniqueColumns = $columns;

        return $this->insert($values);
    }

    public function delete(): bool
    {
        [$dml, $params] = parent::delete();

        try {
            $this->exec($dml, $params);

            return true;
        } catch (SqlQueryError|SqlTransactionError $e) {
            report($e);

            return false;
        }
    }

    /**
     * @throws SqlQueryError|SqlTransactionError
     * @return int|null Number of rows deleted, or null if the driver cannot report it.
     */
    public function deleteAffectedRows(): int|null
    {
        [$dml, $params] = parent::delete();

        return $this->exec($dml, $params)->getRowCount();
    }

    /**
     * Delete records and return deleted data (PostgreSQL, SQLite 3.35+)
     *
     * @param array<int, string> $columns
     * @return Collection<array<string, mixed>>
     */
    public function deleteReturning(array $columns = ['*']): Collection
    {
        $this->ast->returning = array_unique($columns);

        [$dml, $params] = parent::delete();

        try {
            $result = $this->exec($dml, $params);

            $collection = new Collection('array');

            foreach ($result as $row) {
                $collection->add($row);
            }

            return $collection;
        } catch (SqlQueryError|SqlTransactionError $e) {
            report($e);

            return new Collection('array');
        }
    }

    /**
     * @return Collection<mixed>
     */
    public function get(): Collection
    {
        $this->ast->action = Action::SELECT;

        [$dml, $params] = $this->toSql();

        $result = $this->exec($dml, $params);

        $collection = new Collection('array');

        foreach ($result as $row) {
            $collection->add($row);
        }

        return $collection;
    }

    /**
     * @return object|array<string, mixed>|null
     */
    public function first(): object|array|null
    {
        $this->ast->action = Action::SELECT;

        $this->limit(1);

        return $this->get()->first();
    }
}
