<?php

declare(strict_types=1);

namespace Phenix\Validation\Concerns;

use function is_finite;
use function strlen;

trait HasDecimalPlaces
{
    private function decimalPlacesMessage(int $places): string
    {
        return trans_choice('validation.decimals', $places, ['field' => $this->getFieldForHumans()]);
    }

    private function decimalPlaces(float $value): int|null
    {
        if (! is_finite($value)) {
            return null;
        }

        [$mantissa, $exponent] = explode('e', json_encode($value, JSON_THROW_ON_ERROR)) + [1 => '0'];
        $fraction = explode('.', $mantissa)[1] ?? '';

        return max(0, strlen(rtrim($fraction, '0')) - (int) $exponent);
    }
}
