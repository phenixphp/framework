<?php

declare(strict_types=1);

namespace Phenix\Database;

use Phenix\Database\Constants\Driver;
use Phenix\Database\Constants\SqlMode;

/**
 * Aggregate calls (count(), exists(), doesntExist()) mutate this instance:
 * they replace its selection and, on PostgreSQL, drop its lock. Clone the
 * subquery first if it must be reused afterwards as a row query.
 */
class Subquery extends QueryGenerator
{
    protected string $alias;

    public function __construct(Driver $driver = Driver::MYSQL)
    {
        parent::__construct($driver);

        // Subqueries compile from this same instance (callbacks and embedding),
        // so aggregate calls must apply to it directly.
        $this->aggregateMutation = true;
    }

    public function as(string $alias): self
    {
        $this->alias = $alias;

        return $this;
    }

    public function toSql(SqlMode $sqlMode = SqlMode::Prepared): array
    {
        [$dml, $arguments] = parent::toSql($sqlMode);

        if (isset($this->alias)) {
            $alias = Wrapper::column($this->driver, $this->alias);

            return ["({$dml}) AS {$alias}", $arguments];
        }

        return ["({$dml})", $arguments];
    }

    public static function make(): self
    {
        return new self();
    }
}
