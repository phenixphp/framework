<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Internal;

use Amp\Http\Server\Request;
use Tests\Feature\Requests\StoreUserRequest;

class StopOnFailureRequest extends StoreUserRequest
{
    public function __construct(Request $request)
    {
        parent::__construct($request);

        $this->validator->stopOnFailure();
    }

    public function invalidInput(): array
    {
        return $this->validateInput()->invalid();
    }
}
