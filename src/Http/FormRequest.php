<?php

declare(strict_types=1);

namespace Phenix\Http;

use Amp\ByteStream\ReadableStream;
use Phenix\Validation\Validator;

abstract class FormRequest extends Request
{
    private bool|null $isValid = null;

    protected Validator|null $validator = null;

    abstract protected function rules(): array;

    public function setBody(ReadableStream|string $body): void
    {
        parent::setBody($body);

        $this->isValid = null;
        $this->validator = null;
    }

    public function isValid(): bool
    {
        $this->validateInput();

        return $this->isValid ?? false;
    }

    protected function validateInput(): Validator
    {
        if ($this->validator !== null) {
            return $this->validator;
        }

        $validator = new Validator();
        $validator->setRules($this->rules());
        $validator->setData($this->toArray());
        $this->isValid = $validator->passes();

        return $this->validator = $validator;
    }

    public function errors(): array
    {
        return $this->validateInput()->failing();
    }

    public function validated(): array
    {
        return $this->validateInput()->validated();
    }
}
