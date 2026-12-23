<?php

declare(strict_types=1);

namespace Tests\Unit\Routing\Internal;

use Closure;
use Phenix\Http\Response;
use Tests\Feature\Requests\StoreUserRequest;

class ItemController
{
    public function __construct(private Closure $record)
    {
    }

    public function store(StoreUserRequest $request): Response
    {
        ($this->record)('store');

        return response()->plain((string) $request->route()->get('id'));
    }
}
