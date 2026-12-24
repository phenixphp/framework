<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Numbers;

use Phenix\Validation\Rules\Between;

class NumericBetween extends Between
{
    public function __construct(float|int $min, float|int $max)
    {
        $this->assertOrdered($min, $max);

        parent::__construct($min, $max);
    }
}
