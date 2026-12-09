<?php

declare(strict_types=1);

namespace Phenix\Database\Concerns\Query;

use Amp\Sql\SqlResult;

trait HasRawQueries
{
    public function unprepared(string $sql): SqlResult
    {
        return $this->getExecutor()->query($sql);
    }
}
