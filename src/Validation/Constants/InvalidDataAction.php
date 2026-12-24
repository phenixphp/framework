<?php

declare(strict_types=1);

namespace Phenix\Validation\Constants;

/** @internal */
enum InvalidDataAction
{
    case COPY_VALUE;

    case BUILD_CONTAINER;
}
