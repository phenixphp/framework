<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use Phenix\Facades\Translator;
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

    public function message(): string|null
    {
        if ($this->min === $this->max && Translator::has('validation.decimals')) {
            return $this->decimalPlacesMessage((int) $this->min);
        }

        if (! Translator::has('validation.decimals_between')) {
            return parent::message();
        }

        return trans('validation.decimals_between', [
            'field' => $this->getFieldForHumans(),
            'min' => $this->min,
            'max' => $this->max,
        ]);
    }
}
