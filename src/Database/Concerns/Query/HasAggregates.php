<?php

declare(strict_types=1);

namespace Phenix\Database\Concerns\Query;

use Phenix\Database\Constants\Action;
use Phenix\Database\Constants\Driver;
use Phenix\Database\Constants\Operator;
use Phenix\Database\Funct;

trait HasAggregates
{
    public function count(string $column = '*'): array|int
    {
        $query = $this->aggregateMutation ? $this : clone $this;

        // PostgreSQL rejects row locks on aggregate queries.
        if ($this->driver === Driver::POSTGRESQL && $query->isLocked()) {
            $query->unlock();
        }

        $query->ast->action = Action::SELECT;
        $query->ast->columns = [Funct::count($column)];

        return $query->toSql();
    }

    public function exists(): array|bool
    {
        $query = $this->aggregateMutation ? $this : clone $this;

        $query->ast->action = Action::EXISTS;
        $query->ast->columns = [Operator::EXISTS->value];

        return $query->toSql();
    }

    public function doesntExist(): array|bool
    {
        $query = $this->aggregateMutation ? $this : clone $this;

        $query->ast->action = Action::EXISTS;
        $query->ast->columns = [Operator::NOT_EXISTS->value];

        return $query->toSql();
    }
}
