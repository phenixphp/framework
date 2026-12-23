<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use Phenix\Validation\Concerns\HasDecimalPlaces;
use Phenix\Validation\Rules\Between;

class DecimalDigitsBetween extends Between
{
    use HasDecimalPlaces;

    public function passes(): bool
    {
        $places = $this->decimalPlaces($this->getValue());

        return $places !== null && $places >= $this->min && $places <= $this->max;
    }
}
