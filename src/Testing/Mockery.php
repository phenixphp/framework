<?php

declare(strict_types=1);

namespace Phenix\Testing;

use Mockery as MockeryBase;
use Mockery\MockInterface;
use Phenix\App;
use ReflectionClass;

/**
 * @template TObject as object
 *
 * @mixin TObject|MockInterface
 */
class Mockery extends MockeryBase
{
    /**
     * The object being mocked.
     *
     * @readonly
     *
     * @var TObject|MockInterface
     */
    private object $mock;

    /**
     * Creates a new mock instance.
     *
     * @param  class-string<TObject>|TObject  $object
     */
    public function __construct(string|object $object)
    {
        /** @var TObject|MockInterface $mock */
        $mock = Mockery::mock($object);

        $this->mock = $mock;
    }

    /**
     * @param class-string $key
     */
    public static function forFacade(string $key, bool $partial = false): MockInterface
    {
        $service = App::make($key);

        if ($service instanceof $key && $service instanceof MockInterface) {
            return $service;
        }

        $mock = parent::mock($partial ? $service::class : $key);

        if ($partial) {
            $mock->shouldAllowMockingProtectedMethods()->makePartial();
            self::copyServiceState($service, $mock);
        }

        App::fake($key, $mock);

        return $mock;
    }

    private static function copyServiceState(object $service, MockInterface $mock): void
    {
        // Keep the configured state while letting fluent methods and internal calls use the mock.
        for ($class = new ReflectionClass($service); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $class->getName()
                    && ! $property->isStatic()
                    && $property->isInitialized($service)) {
                    $property->setValue($mock, $property->getValue($service));
                }
            }
        }
    }

    /**
     * Define mock expectations.
     *
     * @return TObject|MockInterface
     */
    public function expect(callable ...$methods)
    {
        foreach ($methods as $method => $expectation) {
            $method = $this->mock
                ->shouldReceive((string) $method)
                ->atLeast()
                ->once();

            $method->andReturnUsing($expectation);
        }

        return $this->mock;
    }

    /**
     * Proxies calls to the original mock object.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->mock->{$method}(...$arguments);
    }
}
