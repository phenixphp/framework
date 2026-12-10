<?php

declare(strict_types=1);

namespace Phenix;

use Phenix\Contracts\App as AppContract;
use Phenix\Facades\Config;
use Phenix\Runtime\ErrorHandling\GlobalErrorHandler;
use Throwable;

use function array_key_exists;

class AppProxy implements AppContract
{
    private bool $testingMode;

    private int|null $previousErrorReporting = null;

    private array $previousErrorSettings = [];

    public function __construct(
        private App $app
    ) {
        $this->testingMode = false;
        $this->app->onStop($this->restoreErrorReporting(...));
    }

    public function run(): void
    {
        try {
            $this->configureErrorReporting();

            GlobalErrorHandler::register();

            if ($this->testingMode) {
                $this->app->disableSignalTrapping();
            }

            $this->app->run();
        } catch (Throwable $exception) {
            $this->restoreErrorReporting();

            throw $exception;
        }
    }

    public function stop(): void
    {
        try {
            $this->app->stop();
        } finally {
            $this->restoreErrorReporting();
        }
    }

    public function swap(string $key, object $concrete): void
    {
        $this->app->swap($key, $concrete);
    }

    public function register(string $key, mixed $concrete = null): void
    {
        $this->app->register($key, $concrete);
    }

    public function enableTestingMode(): self
    {
        $this->testingMode = true;

        return $this;
    }

    private function configureErrorReporting(): void
    {
        $this->previousErrorReporting ??= error_reporting();

        foreach (['display_errors', 'display_startup_errors', 'log_errors'] as $setting) {
            if (! array_key_exists($setting, $this->previousErrorSettings)) {
                $this->previousErrorSettings[$setting] = ini_get($setting);
            }
        }

        $debug = Config::get('app.debug') === true;

        error_reporting(E_ALL);
        ini_set('display_errors', $debug ? '1' : '0');
        ini_set('display_startup_errors', $debug ? '1' : '0');

        if ($debug) {
            ini_set('log_errors', '1');
        }
    }

    private function restoreErrorReporting(): void
    {
        if ($this->previousErrorReporting === null) {
            return;
        }

        GlobalErrorHandler::restore();

        error_reporting($this->previousErrorReporting);
        $this->previousErrorReporting = null;

        foreach ($this->previousErrorSettings as $setting => $value) {
            if ($value !== false) {
                ini_set($setting, $value);
            }
        }

        $this->previousErrorSettings = [];
    }
}
