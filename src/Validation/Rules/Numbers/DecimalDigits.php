<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use Phenix\Validation\Concerns\HasDecimalPlaces;

class DecimalDigits extends Digits
{
    use HasDecimalPlaces;

    public function passes(): bool
    {
        $places = $this->decimalPlaces($this->getValue());

        return $places === $this->digits;
    }
}
