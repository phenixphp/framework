<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use function strlen;

class FloatingDigitsBetween extends DigitCountBetween
{
    public function passes(): bool
    {
        $number = (string) $this->getValue();

        [$digits,] = explode('.', $number);

        return strlen($digits) >= $this->min && strlen($digits) <= $this->max;
    }
}
