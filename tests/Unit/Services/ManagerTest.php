<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\Unit\Services\Internal\CustomManager;
use Tests\Unit\Services\Internal\TestManager;
use Throwable;
use TypeError;

use function Amp\async;
use function Amp\Future\await;
use function Amp\Future\awaitAll;

class ManagerTest extends TestCase
{
    public function test_cache_is_local_to_each_manager_and_exact_driver_name(): void
    {
        $manager = new TestManager();
        $foo = $manager->driver();
        self::assertSame($foo, $manager->driver('foo'));
        self::assertSame(1, $manager->calls);
        self::assertNotSame($foo, $manager->driver('FOO'));
        self::assertNotSame($foo, (new TestManager())->driver());

        $manager->default = '0';
        self::assertNotSame($foo, $manager->driver());
        self::assertSame($manager->driver('0'), $manager->driver());
    }

    public function test_custom_resolution_does_not_require_conventional_methods(): void
    {
        $manager = new CustomManager();
        self::assertSame('custom', $manager->driver('custom')->name);
    }

    public static function invalidDrivers(): array
    {
        return [[''], ['  '], ['missing'], ['hidden']];
    }

    /** @dataProvider invalidDrivers */
    public function test_invalid_driver_identifies_manager_and_name(string $name): void
    {
        $manager = new TestManager();
        $foo = $manager->driver();

        try {
            $manager->driver($name);
            self::fail('Expected invalid driver');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(TestManager::class, $exception->getMessage());
            self::assertStringContainsString("[{$name}]", $exception->getMessage());
        }

        self::assertSame($foo, $manager->driver());
    }

    public function test_blank_default_is_rejected_before_custom_resolution(): void
    {
        $manager = new CustomManager();
        $manager->default = ' ';
        $this->expectException(InvalidArgumentException::class);
        $manager->driver();
    }

    public function test_factory_must_support_invocation_without_arguments(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('createBrokenDriver');
        (new TestManager())->driver('broken');
    }

    public function test_invalid_return_type_does_not_poison_cache(): void
    {
        $manager = new TestManager();
        $manager->factory = static fn () => false;

        try {
            $manager->driver();
            self::fail('Expected type error');
        } catch (TypeError $error) {
            self::assertStringContainsString('createFooDriver', $error->getMessage());
        }

        $manager->factory = null;
        self::assertInstanceOf(stdClass::class, $manager->driver());
    }

    public static function cycles(): array
    {
        return [['foo', false], ['alias', false], ['foo', true], ['alias', true]];
    }

    /** @dataProvider cycles */
    public function test_cycles_fail_and_can_be_retried(string $dependency, bool $inFiber): void
    {
        $manager = new TestManager();
        $manager->factory = static fn () => $manager->driver($dependency);

        try {
            if ($inFiber) {
                async($manager->driver(...))->await(new TimeoutCancellation(3));
            } else {
                $manager->driver();
            }

            self::fail('Expected a cycle');
        } catch (LogicException $exception) {
            self::assertStringContainsString('foo', $exception->getMessage());
        }

        $manager->factory = null;
        self::assertSame($manager->driver(), $manager->driver('alias'));
    }

    public function test_concurrent_callers_share_one_creation(): void
    {
        $manager = new TestManager();
        $gate = new DeferredFuture();
        $timeout = new TimeoutCancellation(3);
        $manager->factory = static function () use ($gate, $timeout): object {
            $gate->getFuture()->await($timeout);

            return new stdClass();
        };

        $calls = [];

        for ($i = 0; $i < 10; ++$i) {
            $calls[] = async($manager->driver(...));
        }

        async($gate->complete(...))->await($timeout);
        $results = await($calls, $timeout);
        self::assertSame(1, $manager->calls);

        foreach ($results as $result) {
            self::assertSame($manager->driver(), $result);
        }
    }

    public function test_unrelated_driver_can_resolve_while_first_is_suspended(): void
    {
        $manager = new TestManager();
        $gate = new DeferredFuture();
        $timeout = new TimeoutCancellation(3);
        $manager->factory = static function () use ($gate, $timeout): object {
            $gate->getFuture()->await($timeout);

            return new stdClass();
        };

        $first = async($manager->driver(...));

        try {
            $bar = async($manager->driver(...), 'bar')->await($timeout);
        } finally {
            $gate->complete();
        }

        self::assertNotSame($bar, $first->await($timeout));
    }

    public static function failures(): array
    {
        return [[new RuntimeException('Factory failed')], [new CancelledException()]];
    }

    /** @dataProvider failures */
    public function test_concurrent_failure_preserves_cause_and_allows_retry(Throwable $failure): void
    {
        $manager = new TestManager();
        $bar = $manager->driver('bar');
        $gate = new DeferredFuture();
        $timeout = new TimeoutCancellation(3);
        $manager->factory = static function () use ($gate, $timeout, $failure): never {
            $gate->getFuture()->await($timeout);

            throw $failure;
        };

        $calls = [async($manager->driver(...)), async($manager->driver(...), 'foo')];
        async($gate->complete(...))->await($timeout);
        [$errors] = awaitAll($calls, $timeout);
        self::assertSame($failure, $errors[0]);
        self::assertSame($failure, $errors[1]);
        self::assertSame(1, $manager->calls);
        self::assertSame($bar, $manager->driver('bar'));

        $manager->factory = null;
        self::assertSame($manager->driver(), $manager->driver());
        self::assertSame(2, $manager->calls);
    }
}
