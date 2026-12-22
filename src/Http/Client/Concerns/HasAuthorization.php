<?php

declare(strict_types=1);

namespace Phenix\Http\Client\Concerns;

use SensitiveParameter;

trait HasAuthorization
{
    public function withBasicAuth(
        string $username,
        #[SensitiveParameter]
        string $password
    ): self {
        $credentials = base64_encode("{$username}:{$password}");

        return $this->withHeaders(['Authorization' => "Basic {$credentials}"]);
    }

    public function withToken(#[SensitiveParameter] string $token, string $type = 'Bearer'): self
    {
        return $this->withHeaders(['Authorization' => "{$type} {$token}"]);
    }
}
