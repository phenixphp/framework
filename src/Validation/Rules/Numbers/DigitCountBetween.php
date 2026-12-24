<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use Phenix\Validation\Rules\Between;

abstract class DigitCountBetween extends Between
{
    public function __construct(float|int $min, float|int $max)
    {
        parent::__construct(abs($min), abs($max));

        $this->assertOrdered($this->min, $this->max);
    }
}
