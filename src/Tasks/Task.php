<?php

declare(strict_types=1);

namespace Phenix\Tasks;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Sync\Channel;
use Phenix\AppBuilder;
use Phenix\AppProxy;
use Phenix\Facades\Config;
use Phenix\Tasks\Contracts\Task as TaskContract;
use Phenix\Tasks\Exceptions\BootstrapAppException;
use Throwable;

abstract class Task implements TaskContract
{
    protected int $timeout = 60;

    private string|null $environment = null;

    private bool $environmentCaptured = false;

    private static array $loadedEnvironment = [];

    private static array $loadedServer = [];

    abstract protected function handle(Channel $channel, Cancellation $cancellation): mixed;

    public static function setBootingSettings(): void
    {
        if (getenv('PHENIX_BASE_PATH') === false) {
            putenv('PHENIX_BASE_PATH=' . base_path());
            $_ENV['PHENIX_BASE_PATH'] = base_path();
        }
    }

    public function run(Channel $channel, Cancellation $cancellation): mixed
    {
        if ($this->environmentCaptured) {
            foreach (self::$loadedEnvironment as $key => $value) {
                if (isset($_ENV[$key]) && $_ENV[$key] === $value) {
                    unset($_ENV[$key]);
                }
            }

            self::$loadedEnvironment = [];

            foreach (self::$loadedServer as $key => $value) {
                if (isset($_SERVER[$key]) && $_SERVER[$key] === $value) {
                    unset($_SERVER[$key]);
                }
            }

            self::$loadedServer = [];

            if ($this->environment === null) {
                putenv('PHENIX_ENV');
            } else {
                putenv("PHENIX_ENV={$this->environment}");
            }
        }

        $before = $_ENV;
        $serverBefore = $_SERVER;

        try {
            $app = self::bootApplication();
        } finally {
            if ($this->environmentCaptured) {
                foreach (array_diff_key($_ENV, $before) as $key => $value) {
                    if ($key !== 'PHENIX_BASE_PATH' && $key !== 'PHENIX_ENV') {
                        self::$loadedEnvironment[$key] = $value;
                    }
                }

                self::$loadedServer = array_diff_key($_SERVER, $serverBefore);
            }
        }

        if (Config::get('app.debug')) {
            $app->enableTestingMode();
        }

        try {
            $cancellation->throwIfRequested();

            return $this->handle($channel, $cancellation);
        } catch (CancelledException $e) {
            report($e);

            return Result::failure(message: $e->getMessage());
        } catch (Throwable $th) {
            report($th);

            return Result::failure(message: $th->getMessage());
        }
    }

    public function output(): Result
    {
        return WorkerPool::submit($this)->await();
    }

    public function setTimeout(int $timeout): void
    {
        $this->timeout = $timeout;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function captureEnvironment(): void
    {
        $environment = getenv('PHENIX_ENV');
        $this->environment = $environment === false ? null : $environment;
        $this->environmentCaptured = true;
    }

    protected static function bootApplication(): AppProxy
    {
        $basePath = $_ENV['PHENIX_BASE_PATH'] ?? getenv('PHENIX_BASE_PATH');

        if (! $basePath) {
            throw new BootstrapAppException('App base path is not set, called by ' . static::class);
        }

        $selector = getenv('PHENIX_ENV');
        $environment = $selector === false ? null : $selector;

        return AppBuilder::build($basePath, $environment);
    }
}
