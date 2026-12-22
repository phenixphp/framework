<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

class LargeStreamedRequest extends LimitedStreamedRequest
{
    protected function bodySizeLimit(): int
    {
        return 131073;
    }
}
