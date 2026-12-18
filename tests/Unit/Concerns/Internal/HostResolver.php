<?php

declare(strict_types=1);

namespace Tests\Unit\Concerns\Internal;

use Phenix\Concerns\ResolveHost;

class HostResolver
{
    use ResolveHost {
        resolvePublicHost as public;
        resolveBindHost as public;
        resolveBindPort as public;
    }
}
