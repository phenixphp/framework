<?php

declare(strict_types=1);

namespace Phenix\Database\Concerns\Query;

use Amp\Sql\SqlQueryError;
use Amp\Sql\SqlTransactionError;

trait HasAffectedRows
{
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
     * @throws SqlQueryError|SqlTransactionError
     * @return int|null Number of rows deleted, or null if the driver cannot report it.
     */
    public function deleteAffectedRows(): int|null
    {
        [$dml, $params] = parent::delete();

        return $this->exec($dml, $params)->getRowCount();
    }
}
