<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules\Dates;

use DateTime;
use Phenix\Validation\Rules\Rule;

use function is_string;

class Format extends Rule
{
    public function __construct(
        protected string $format
    ) {
    }

    public function passes(): bool
    {
        $value = $this->getValue();

        if (! is_string($value) || str_contains($value, "\0")) {
            return false;
        }

        return DateTime::createFromFormat($this->format, $value) !== false
            && DateTime::getLastErrors() === false;
    }

    public function message(): string|null
    {
        return trans('validation.date.format', ['field' => $this->getFieldForHumans(), 'format' => $this->format]);
    }
}
