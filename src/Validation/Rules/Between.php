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
        $this->signedMin = $min;
        $this->signedMax = $max;
        $this->min = abs($min);
        $this->max = abs($max);
    }

    public function passes(): bool
    {
        [$min, $max] = $this->limits();
        $value = $this->getValue();

        return $value >= $min && $value <= $max;
    }

    public function message(): string|null
    {
        [$min, $max] = $this->limits();

        $key = match ($this->getValueType()) {
            'string' => 'validation.between.string',
            'array' => 'validation.between.array',
            'object' => 'validation.between.file',
            default => 'validation.between.numeric',
        };

        return trans($key, [
            'field' => $this->getFieldForHumans(),
            'min' => $min,
            'max' => $max,
        ]);
    }

    protected function assertOrdered(float|int $min, float|int $max): void
    {
        if ($min > $max) {
            throw new InvalidArgumentException('The minimum must not exceed the maximum.');
        }
    }

    /** @return array{float|int, float|int} */
    private function limits(): array
    {
        $min = $this->resolveLimit($this->signedMin);
        $max = $this->resolveLimit($this->signedMax);
        $this->assertOrdered($min, $max);

        return [$min, $max];
    }
}
