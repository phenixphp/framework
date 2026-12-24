<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules;

class Unique extends Exists
{
    public function passes(): bool
    {
        return $this->queryForValue()->count() === 0;
    }

    public function message(): string|null
    {
        return trans('validation.unique', [
            'field' => $this->getFieldForHumans(),
        ]);
    }
}
