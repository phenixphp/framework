<?php

declare(strict_types=1);

namespace Tests\Unit\Routing\Internal;

use Phenix\Http\Response;
use Tests\Feature\Requests\StoreUserRequest;

abstract class AbstractItemController implements ItemActions
{
    abstract public function store(StoreUserRequest $request): Response;
}
