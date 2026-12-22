<?php

declare(strict_types=1);

namespace Phenix\Http\Requests\Concerns;

use Amp\Http\Server\FormParser\BufferedFile;
use Phenix\Http\Contracts\BodyParser;

trait InteractsWithInput
{
    public function body(string|null $key = null, array|string|int|null $default = null): BodyParser|BufferedFile|array|string|int|float|bool|null
    {
        $body = $this->bodyParser();

        if ($key !== null) {
            return $body->get($key, $default);
        }

        return $body;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $parser = $this->bodyParser();

        if ($parser->has($key) && ! $parser->hasFile($key)) {
            return $parser->get($key);
        }

        return $this->currentQuery()->parameter($key) ?? $default;
    }

    public function file(string $key): BufferedFile|null
    {
        return $this->bodyParser()->getFile($key);
    }

    public function all(): array
    {
        return $this->bodyParser()->toArray() + $this->currentQuery()->parameters();
    }

    public function toArray(): array
    {
        return $this->bodyParser()->toArray();
    }
}
