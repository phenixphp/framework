<?php

declare(strict_types=1);

namespace Phenix\Validation\Concerns;

use function strlen;

trait HasDecimalPlaces
{
    private function decimalPlacesMessage(int $places): string
    {
        return trans_choice('validation.decimals', $places, ['field' => $this->getFieldForHumans()]);
    }

    private function decimalPlaces(float $value): int|null
    {
        // Format the float with the shortest round-trip representation and a fixed decimal separator.
        $decimal = sprintf('%.*H', -1, $value);

        if (preg_match('/\A-?[0-9]++(?:\.([0-9]++))?(?:E([+-]?[0-9]++))?\z/', $decimal, $matches) !== 1) {
            return null;
        }

        $fraction = $matches[1] ?? '';
        $exponent = (int) ($matches[2] ?? 0);

        return max(0, strlen(rtrim($fraction, '0')) - $exponent);
    }
}
