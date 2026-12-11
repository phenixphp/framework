<?php

declare(strict_types=1);

namespace Phenix\Runtime;

use Adbar\Dot;
use Phenix\Exceptions\RuntimeException;
use Phenix\Util\Directory;
use SplFixedArray;

use function array_key_exists;

class Config
{
    /**
     * @var Dot<string, array|string|int|bool>
     */
    private Dot $settings;

    /**
     * @param array<string, array|string|int|bool> $settings
     */
    public function __construct(array $settings)
    {
        $this->settings = new Dot($settings, true);
    }

    public static function build(): self
    {
        /** @var SplFixedArray<string> $paths */
        $paths = SplFixedArray::fromArray(Directory::all(base_path('config')));
        $settings = [];
        $sources = [];

        foreach ($paths as $path) {
            if (pathinfo($path, PATHINFO_EXTENSION) !== 'php') {
                continue;
            }

            $key = self::getKey($path);

            if (array_key_exists($key, $sources)) {
                throw new RuntimeException("Duplicate configuration key {$key} in {$sources[$key]} and {$path}");
            }

            $sources[$key] = $path;
            $settings[$key] = require $path;
        }

        return new self($settings);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->settings->get($key) ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->settings->set($key, $value);
    }

    public function has(string $key): bool
    {
        return $this->settings->has($key);
    }

    private static function getKey(string $path): string
    {
        $path = explode(DIRECTORY_SEPARATOR, $path);

        $name = array_pop($path);

        return substr($name, 0, -4);
    }
}
