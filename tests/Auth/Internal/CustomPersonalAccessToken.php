<?php

declare(strict_types=1);

namespace Tests\Auth\Internal;

use Phenix\Auth\PersonalAccessToken;

class CustomPersonalAccessToken extends PersonalAccessToken
{
    public static function table(): string
    {
        return 'custom_access_tokens';
    }
}
