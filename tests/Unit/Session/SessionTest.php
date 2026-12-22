<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use Amp\DeferredFuture;
use Amp\Http\Server\Session\SessionFactory;
use Amp\Http\Server\Session\SessionStorage;
use Phenix\Http\Session;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function Amp\async;

class SessionTest extends TestCase
{
    public function test_refresh_preserves_data_and_only_releases_its_own_lock(): void
    {
        $factory = new SessionFactory();
        $session = new Session($factory->create(null));
        $session->put('name', 'Phenix');
        $oldId = $session->getId();

        $session->refresh();

        self::assertFalse($session->isLocked());
        self::assertNotSame($oldId, $session->getId());
        self::assertNull((new Session($factory->create($oldId)))->get('name'));
        self::assertSame('Phenix', (new Session($factory->create($session->getId())))->get('name'));

        $session->lock();
        $session->refresh();

        self::assertTrue($session->isLocked());

        $session->unlock();

        self::assertFalse($session->isLocked());
    }

    /** @dataProvider operations */
    public function test_failed_write_releases_only_the_operation_lock(string $operation, array $arguments): void
    {
        $error = new RuntimeException('write failed');
        $storage = $this->createMock(SessionStorage::class);
        $storage->method('write')->willThrowException($error);
        $factory = new SessionFactory(storage: $storage);

        foreach ([false, true] as $nested) {
            $session = new Session($factory->create(null));

            if ($nested) {
                $session->lock();
            }

            try {
                $session->{$operation}(...$arguments);
                self::fail('Expected a storage failure.');
            } catch (RuntimeException $caught) {
                self::assertSame($error, $caught);
            }

            self::assertSame($nested, $session->isLocked());
            $session->unlockAll();
        }
    }

    public static function operations(): iterable
    {
        yield ['put', ['name', 'Phenix']];
        yield ['delete', ['name']];
        yield ['clear', []];
        yield ['refresh', []];
    }

    public function test_fibers_serialize_updates_to_the_same_session(): void
    {
        $factory = new SessionFactory();
        $first = new Session($factory->create(null));
        $first->put('count', 0);
        $second = new Session($factory->create($first->getId()));
        $held = new DeferredFuture();
        $release = new DeferredFuture();

        $writer = async(function () use ($first, $held, $release): void {
            $first->lock();
            $first->set('count', 1);
            $held->complete();
            $release->getFuture()->await();
            $first->commit();
        });

        $held->getFuture()->await();
        $reader = async(function () use ($second): void {
            $second->lock();
            $second->set('count', $second->get('count') + 1);
            $second->commit();
        });

        async(function () use ($reader, $release): void {
            $release->complete();
            self::assertFalse($reader->isComplete());
        })->await();

        $writer->await();
        $reader->await();

        self::assertSame(2, (new Session($factory->create($first->getId())))->get('count'));
    }
}
