<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use function strlen;

class DigitsBetween extends DigitCountBetween
{
    public function passes(): bool
    {
        $value = $this->getValue();

        $digits = match ($this->getValueType()) {
            'integer', 'double' => strlen((string) $value),
            default => $value,
        };

        return $digits >= $this->min && $digits <= $this->max;
    }

    public function message(): string|null
    {
        return trans('validation.digits_between', [
            'field' => $this->getFieldForHumans(),
            'min' => $this->min,
            'max' => $this->max,
        ]);
    }
}
