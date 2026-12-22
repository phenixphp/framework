<?php

declare(strict_types=1);

namespace Tests\Unit\Routing\Console;

use Phenix\Facades\Route;
use Tests\TestCase;

class RouteListFilterTest extends TestCase
{
    public function test_name_filter_keeps_zero_and_excludes_anonymous_routes(): void
    {
        Route::get('/unnamed', fn () => response()->plain('Unnamed'));
        Route::get('/zero', fn () => response()->plain('Zero'))->name('0');
        Route::post('/another', fn () => response()->plain('Another'))->name('another');

        $json = $this->phenix('route:list', ['--name' => '0', '--path' => '/zero', '--method' => 'GET', '--json' => true]);

        $json->assertCommandIsSuccessful();
        $routes = json_decode($json->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['/zero'], array_column($routes, 'path'));
        self::assertSame(['0'], array_column($routes, 'name'));

        $table = $this->phenix('route:list', ['--name' => '0']);
        $table->assertCommandIsSuccessful();

        self::assertStringContainsString('/zero', $table->getDisplay());
        self::assertStringNotContainsString('/unnamed', $table->getDisplay());
        self::assertStringNotContainsString('/another', $table->getDisplay());
    }
}
