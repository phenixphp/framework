<?php

declare(strict_types=1);

namespace Tests\Unit\Exceptions\Internal;

use Amp\Cancellation;
use Amp\Sync\Channel;
use LogicException;
use Phenix\Exceptions\RuntimeException;
use Phenix\Tasks\Task;

class FailingTask extends Task
{
    protected function handle(Channel $channel, Cancellation $cancellation): never
    {
        throw new RuntimeException('Worker failed', 41, new LogicException('private cause', 12));
    }
}
