<?php

declare(strict_types=1);

namespace Tests\Unit\Routing\Internal;

use Closure;
use Phenix\Http\Request;
use Phenix\Http\Response;

class ItemController extends AbstractItemController
{
    public function __construct(private Closure $record)
    {
    }

    public function store(Request $request): Response
    {
        ($this->record)('store');

        return response()->plain((string) $request->route()->get('id'));
    }
}
