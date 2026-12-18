<?php

declare(strict_types=1);

namespace Phenix\Crypto\Exceptions;

use RuntimeException;
use Throwable;

class DecryptException extends RuntimeException
{
    public function __construct(string $message = 'Decryption failed.', int $code = 0, Throwable|null $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
