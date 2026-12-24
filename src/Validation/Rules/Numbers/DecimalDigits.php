<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use Phenix\Facades\Translator;
use Phenix\Validation\Concerns\HasDecimalPlaces;

class DecimalDigits extends Digits
{
    use HasDecimalPlaces;

    public function passes(): bool
    {
        $places = $this->decimalPlaces($this->getValue());

        return $places === $this->digits;
    }

    public function message(): string|null
    {
        if (! Translator::has('validation.decimals')) {
            return parent::message();
        }

        return $this->decimalPlacesMessage($this->digits);
    }
}
