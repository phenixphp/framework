<?php

declare(strict_types=1);

namespace Tests\Unit\Configurations;

use InvalidArgumentException;
use Phenix\Configurations\Cors;
use Phenix\Facades\Config;
use Tests\TestCase;

class CorsBuildTest extends TestCase
{
    public function testBuildUsesCurrentConfigurationWithoutMutatingPreviousInstances(): void
    {
        Config::set('cors', ['origins' => 'https://first.example']);
        $first = Cors::build();

        Config::set('cors', ['origins' => 'https://second.example', 'max_age' => 42]);
        $second = Cors::build();

        self::assertSame(['https://first.example'], $first->toArray()['origins']);
        self::assertSame(['https://second.example'], $second->toArray()['origins']);
        self::assertSame(42, $second->toArray()['max_age']);
    }

    public function testBuildRejectsMissingConfiguration(): void
    {
        Config::set('cors', null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('CORS configuration');
        Cors::build();
    }
}
