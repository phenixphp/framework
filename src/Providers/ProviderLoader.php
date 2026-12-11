<?php

declare(strict_types=1);

namespace Phenix\Providers;

use League\Container\Container;
use Phenix\Exceptions\RuntimeException;
use Phenix\Facades\Config;
use Phenix\Packages\PackageManifest;
use ReflectionClass;

use function is_string;

class ProviderLoader
{
    public function __construct(private PackageManifest $manifest)
    {
    }

    public function register(Container $container): void
    {
        $configured = Config::get('app.providers', []);

        if (! is_iterable($configured)) {
            throw new RuntimeException('Service providers from app.providers must be iterable.');
        }

        $providers = [];
        $seen = [];

        foreach (['app.providers' => $configured, 'package manifest' => $this->manifest->providers()] as $source => $entries) {
            foreach ($entries as $key => $provider) {
                $name = $this->validate($provider, $source, $key);
                $canonical = strtolower($name);

                if (! isset($seen[$canonical])) {
                    $seen[$canonical] = true;
                    $providers[] = $name;
                }
            }
        }

        foreach ($providers as $provider) {
            $container->addServiceProvider(new $provider());
        }
    }

    /**
     * @return class-string<ServiceProvider>
     */
    private function validate(mixed $provider, string $source, mixed $key): string
    {
        if (! is_string($provider) || ! class_exists($provider) || ! is_subclass_of($provider, ServiceProvider::class)) {
            $name = is_string($provider) ? $provider : get_debug_type($provider);

            throw new RuntimeException("Service provider {$name} at {$source}[{$key}] is invalid.");
        }

        $reflection = new ReflectionClass($provider);
        $constructor = $reflection->getConstructor();

        if (! $reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
            throw new RuntimeException("Service provider {$provider} at {$source}[{$key}] cannot be instantiated without arguments.");
        }

        return $reflection->getName();
    }
}
