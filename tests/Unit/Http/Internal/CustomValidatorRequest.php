<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Internal;

use Amp\Http\Server\Request;
use Phenix\Validation\Validator;
use Tests\Feature\Requests\StoreUserRequest;

class CustomValidatorRequest extends StoreUserRequest
{
    public int $rulesCalls = 0;

    public function __construct(Request $request, Validator $validator)
    {
        parent::__construct($request);

        $this->validator = $validator;
    }

    public function rules(): array
    {
        $this->rulesCalls++;

        return parent::rules();
    }
}
