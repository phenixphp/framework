<?php

declare(strict_types=1);

namespace Phenix\Http;

use Amp\ByteStream\ReadableStream;
use Amp\Http\Server\Request as ServerRequest;
use Phenix\Validation\Validator;

abstract class FormRequest extends Request
{
    private bool|null $isValid = null;

    private Validator|null $validatedBy = null;

    protected Validator $validator;

    public function __construct(ServerRequest $request)
    {
        parent::__construct($request);

        $this->validator = new Validator();
    }

    abstract protected function rules(): array;

    public function __clone(): void
    {
        $this->request = clone $this->request;
        $this->resetValidation();
    }

    public function setBody(ReadableStream|string $body): void
    {
        parent::setBody($body);

        $this->resetValidation();
    }

    private function resetValidation(): void
    {
        $this->isValid = null;
        $this->validatedBy = null;
    }

    protected function createValidator(): Validator
    {
        return clone $this->validator;
    }

    public function isValid(): bool
    {
        $this->validateInput();

        return $this->isValid ?? false;
    }

    protected function validateInput(): Validator
    {
        if ($this->validatedBy !== null) {
            return $this->validatedBy;
        }

        $validator = $this->createValidator();
        $validator->setRules($this->rules());
        $validator->setData($this->toArray());
        $this->isValid = $validator->passes();

        return $this->validatedBy = $validator;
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
