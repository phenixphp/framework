<?php

declare(strict_types=1);

namespace Tests\Unit\Validation\Internal;

use Phenix\Http\FormRequest;
use Phenix\Validation\Types\Arr;
use Phenix\Validation\Types\Str;

class NestedUserRequest extends FormRequest
{
    protected function rules(): array
    {
        return [
            'user' => Arr::required()->define([
                'name' => Str::nullable(),
                'nickname' => Str::optional(),
            ]),
        ];
    }
}
