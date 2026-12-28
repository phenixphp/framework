<?php

declare(strict_types=1);

namespace Phenix\Database;

use Phenix\Database\Constants\Driver;
use Phenix\Database\Contracts\RawValue;

use function is_int;

/**
 * Inline rendering assumes the default MySQL sql_mode, where backslash is an
 * escape character. Under NO_BACKSLASH_ESCAPES the escaped backslashes would
 * be taken literally; that mode is not supported by this fallback path.
 */
class Value implements RawValue
{
    public function __construct(
        protected readonly string|int $value,
        protected readonly Driver|null $driver = null
    ) {
        // ..
    }

    public function __toString(): string
    {
        if (is_int($this->value)) {
            return (string) $this->value;
        }

        $escaped = $this->driver === Driver::MYSQL
            ? str_replace(['\\', "'"], ['\\\\', "''"], $this->value)
            : str_replace("'", "''", $this->value);

        return "'{$escaped}'";
    }

    public static function from(string|int $value, Driver|null $driver = null): self
    {
        return new self($value, $driver);
    }
}
