<?php

declare(strict_types=1);

namespace Phenix\Validation\Rules;

use InvalidArgumentException;

class Between extends Size
{
    protected float|int $min;
    protected float|int $max;

    private float|int $signedMin;
    private float|int $signedMax;

    public function __construct(float|int $min, float|int $max)
    {
        if ($min > $max) {
            throw new InvalidArgumentException('The minimum must not exceed the maximum.');
        }

        $this->signedMin = $min;
        $this->signedMax = $max;
        $this->min = abs($min);
        $this->max = abs($max);
    }

    public function passes(): bool
    {
        $value = $this->getValue();

        return $value >= $this->resolveLimit($this->signedMin) && $value <= $this->resolveLimit($this->signedMax);
    }

    public function message(): string|null
    {
        $value = $this->data->get($this->field) ?? null;
        $type = gettype($value);

        $key = match ($type) {
            'string' => 'validation.between.string',
            'array' => 'validation.between.array',
            'object' => 'validation.between.file',
            default => 'validation.between.numeric',
        };

        return trans($key, [
            'field' => $this->getFieldForHumans(),
            'min' => $this->resolveLimit($this->signedMin),
            'max' => $this->resolveLimit($this->signedMax),
        ]);
    }
}
