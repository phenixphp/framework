<?php

declare(strict_types=1);

namespace Tests\Unit\Runtime;

use Closure;
use ErrorException;
use Phenix\App;
use Phenix\AppProxy;
use Phenix\Exceptions\RuntimeException;
use Phenix\Runtime\Config;
use Phenix\Runtime\ErrorHandling\GlobalErrorHandler;
use Phenix\Runtime\Log;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use Throwable;

use function array_key_exists;

class RuntimeErrorHandlerTest extends TestCase
{
    /** @test */
    public function itKeepsExistingGlobalHandlerWhenStoppingAnUnstartedProxy(): void
    {
        set_error_handler(static fn (): bool => true);

        GlobalErrorHandler::register();

        try {
            $proxy = new AppProxy(new App(__DIR__));
            $proxy->stop();

            $current = set_error_handler(static fn (): bool => true);

            restore_error_handler();

            self::assertInstanceOf(Closure::class, $current);
            self::assertSame('handleError', (new ReflectionFunction($current))->getName());
        } finally {
            GlobalErrorHandler::restore();

            restore_error_handler();
        }
    }

    /** @test */
    public function itRestoresErrorSettingsAfterStartupFailure(): void
    {
        $app = new class (__DIR__) extends App {
            public function run(): void
            {
                throw new RuntimeException('startup failure');
            }
        };
        $app->register(Config::class, new Config(['app' => ['debug' => false]]));
        $proxy = new AppProxy($app);
        $reporting = error_reporting();
        $displayErrors = ini_get('display_errors');

        try {
            $proxy->run();
            self::fail('Expected startup failure');
        } catch (RuntimeException $exception) {
            self::assertSame('startup failure', $exception->getMessage());
            self::assertSame($reporting, error_reporting());
            self::assertSame($displayErrors, ini_get('display_errors'));
        } finally {
            GlobalErrorHandler::restore();
            error_reporting($reporting);
            ini_set('display_errors', $displayErrors);
        }
    }

    /** @test */
    public function itRestoresErrorSettingsAfterStopFailure(): void
    {
        $app = new class (__DIR__) extends App {
            public function run(): void
            {
                // No-op run method for testing stop failure.
            }

            public function stop(): void
            {
                throw new RuntimeException('stop failure');
            }
        };
        $app->register(Config::class, new Config(['app' => ['debug' => false]]));
        $proxy = new AppProxy($app);
        $reporting = error_reporting();
        $displayErrors = ini_get('display_errors');

        try {
            $proxy->run();
            $proxy->stop();
            self::fail('Expected stop failure');
        } catch (RuntimeException $exception) {
            self::assertSame('stop failure', $exception->getMessage());
            self::assertSame($reporting, error_reporting());
            self::assertSame($displayErrors, ini_get('display_errors'));
        } finally {
            GlobalErrorHandler::restore();
            error_reporting($reporting);
            ini_set('display_errors', $displayErrors);
        }
    }

    /** @test */
    public function itRestoresErrorSettingsAfterInternalShutdown(): void
    {
        $app = new class (__DIR__) extends App {
            public function run(): void
            {
                $this->stop();
            }
        };
        $app->register(Config::class, new Config(['app' => ['debug' => false]]));
        $proxy = new AppProxy($app);
        $reporting = error_reporting();
        $displayErrors = ini_get('display_errors');

        try {
            $proxy->run();

            self::assertSame($reporting, error_reporting());
            self::assertSame($displayErrors, ini_get('display_errors'));
        } finally {
            GlobalErrorHandler::restore();
            error_reporting($reporting);
            ini_set('display_errors', $displayErrors);
        }
    }

    /** @test */
    public function itPreservesEnvironmentValues(): void
    {
        $original = [];
        foreach (['PHENIX_RUNTIME_ZERO', 'PHENIX_RUNTIME_EMPTY'] as $key) {
            $original[$key] = [array_key_exists($key, $_ENV), $_ENV[$key] ?? null];
        }

        $_ENV['PHENIX_RUNTIME_ZERO'] = '0';
        $_ENV['PHENIX_RUNTIME_EMPTY'] = '';

        try {
            self::assertSame('0', env('PHENIX_RUNTIME_ZERO'));
            self::assertSame('', env('PHENIX_RUNTIME_EMPTY'));
            self::assertSame('default', env('PHENIX_RUNTIME_MISSING', fn () => 'default'));
        } finally {
            foreach ($original as $key => [$exists, $value]) {
                if ($exists) {
                    $_ENV[$key] = $value;
                } else {
                    unset($_ENV[$key]);
                }
            }
        }
    }

    /** @test */
    public function itLoadsTheZeroEnvironmentFile(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phenix-env-' . bin2hex(random_bytes(8));
        $variable = 'PHENIX_RUNTIME_ENV_FILE_TEST';
        mkdir($path);
        file_put_contents($path . DIRECTORY_SEPARATOR . '.env', "{$variable}=default\n");
        file_put_contents($path . DIRECTORY_SEPARATOR . '.env.0', "{$variable}=zero\n");

        try {
            $code = <<<'PHP'
use Phenix\App;
use Phenix\Runtime\Environment;

require 'vendor/autoload.php';
unset($_ENV['PHENIX_RUNTIME_ENV_FILE_TEST']);
new App($argv[1]);
Environment::load(environment: '0');
echo $_ENV['PHENIX_RUNTIME_ENV_FILE_TEST'];
PHP;
            $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg($path);
            exec($command, $output, $status);

            self::assertSame(0, $status);

            self::assertSame(['zero'], $output);

        } finally {
            unlink($path . DIRECTORY_SEPARATOR . '.env');
            unlink($path . DIRECTORY_SEPARATOR . '.env.0');
            rmdir($path);
        }
    }

    /** @test */
    public function itUsesTheSelectedEnvironmentInReusedTaskProcesses(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phenix-task-env-' . bin2hex(random_bytes(8));
        mkdir($path . DIRECTORY_SEPARATOR . 'config', 0777, true);
        file_put_contents($path . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php', '<?php return ["debug" => false, "providers" => []];');
        file_put_contents($path . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'logging.php', '<?php return ["default" => "stream"];');
        file_put_contents($path . DIRECTORY_SEPARATOR . '.env', "PHENIX_ENV=fromfile\nPHENIX_SELECTOR_TEST=default\n");
        file_put_contents($path . DIRECTORY_SEPARATOR . '.env.0', "PHENIX_SELECTOR_TEST=zero\nPHENIX_INTERPOLATION=\${PHENIX_ENV}\n");
        $code = <<<'PHP'
use Phenix\AppBuilder;
use Tests\Internal\FakeCancellation;
use Tests\Internal\FakeChannel;
use Tests\Unit\Tasks\Internal\BasicTask;

require 'vendor/autoload.php';
$path = $argv[1];
$channel = new FakeChannel();
$cancellation = new FakeCancellation();
$_SERVER['PHENIX_ENV'] = 'stale';
$_ENV['PHENIX_ENV'] = 'stale';
AppBuilder::build($path, null);
echo $_ENV['PHENIX_ENV'], "\n";
unset($_ENV['PHENIX_SELECTOR_TEST'], $_SERVER['PHENIX_SELECTOR_TEST']);
foreach (['0', null, ''] as $selector) {
    if ($selector === null) {
        putenv('PHENIX_ENV');
    } else {
        putenv("PHENIX_ENV={$selector}");
    }
    $task = new BasicTask();
    $task->captureEnvironment();
    $_SERVER['PHENIX_ENV'] = 'stale';
    $task->run($channel, $cancellation);
    echo $_ENV['PHENIX_SELECTOR_TEST'], "\n";
    echo $_SERVER['PHENIX_ENV'] ?? 'cleared', "\n";
    if ($selector === '0') {
        echo $_ENV['PHENIX_INTERPOLATION'], "\n";
    }
}
PHP;

        try {
            $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg($path);
            exec($command, $output, $status);

            self::assertSame(0, $status);

            self::assertSame(['fromfile', 'zero', '0', '0', 'default', 'fromfile', 'default', ''], $output);
        } finally {
            unlink($path . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');
            unlink($path . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'logging.php');
            unlink($path . DIRECTORY_SEPARATOR . '.env');
            unlink($path . DIRECTORY_SEPARATOR . '.env.0');
            rmdir($path . DIRECTORY_SEPARATOR . 'config');
            @unlink($path . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'phenix.log');
            @rmdir($path . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs');
            @unlink($path . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'packages.php');
            @rmdir($path . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'cache');
            @rmdir($path . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework');
            @rmdir($path . DIRECTORY_SEPARATOR . 'storage');
            rmdir($path);
        }
    }

    /** @test */
    public function itPreservesErrorsWhenFallbackLoggingIsUnavailable(): void
    {
        $code = <<<'PHP'
use Phenix\Runtime\ErrorHandling\GlobalErrorHandler;

require 'vendor/autoload.php';
set_exception_handler(function (Throwable $e): void { echo 'delegated:', $e->getMessage(), "\n"; });
GlobalErrorHandler::register();
GlobalErrorHandler::handleException(new RuntimeException('original exception'));
try {
    GlobalErrorHandler::handleError(E_WARNING, 'original warning', __FILE__, __LINE__);
} catch (ErrorException $e) {
    echo 'caught:', $e->getMessage(), "\n";
}
PHP;
        $command = escapeshellarg(PHP_BINARY) . ' -d disable_functions=error_log -r ' . escapeshellarg($code);
        exec($command, $output, $status);

        self::assertSame(0, $status);
        self::assertSame(['delegated:original exception', 'caught:original warning'], $output);
    }

    /** @test */
    public function itPreservesOriginalErrorAndDelegatesExceptionsWhenLoggerFails(): void
    {
        $app = new App(__DIR__);
        $app->register(Log::class, new class () {
            public function error(string $message, array $context): void
            {
                throw new RuntimeException('Logger failed');
            }
        });

        $original = new RuntimeException('Original exception');
        $delegated = null;
        set_exception_handler(function (Throwable $exception) use (&$delegated): void {
            $delegated = $exception;
        });
        GlobalErrorHandler::register();

        try {
            GlobalErrorHandler::handleException($original);
            self::assertSame($original, $delegated);

            try {
                GlobalErrorHandler::handleError(E_WARNING, 'Original warning', __FILE__, __LINE__);
                self::fail('Expected an error exception');
            } catch (ErrorException $exception) {
                self::assertSame('Original warning', $exception->getMessage());
                self::assertSame(E_WARNING, $exception->getSeverity());
            }
        } finally {
            GlobalErrorHandler::restore();
            restore_exception_handler();
        }
    }

    /** @test */
    public function itLoadsOnlyPhpConfigFilesAndRejectsDuplicateKeys(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phenix-runtime-' . bin2hex(random_bytes(8));
        $config = $path . DIRECTORY_SEPARATOR . 'config';
        $nested = $config . DIRECTORY_SEPARATOR . 'nested';

        mkdir($nested, 0777, true);
        file_put_contents($config . DIRECTORY_SEPARATOR . 'app.php', '<?php return ["name" => "test"];');
        file_put_contents($config . DIRECTORY_SEPARATOR . 'ignored.txt', 'not php');

        try {
            new App($path);

            self::assertSame('test', Config::build()->get('app.name'));

            file_put_contents($nested . DIRECTORY_SEPARATOR . 'app.php', '<?php return [];');

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Duplicate configuration key app');

            Config::build();
        } finally {
            @unlink($nested . DIRECTORY_SEPARATOR . 'app.php');
            unlink($config . DIRECTORY_SEPARATOR . 'app.php');
            unlink($config . DIRECTORY_SEPARATOR . 'ignored.txt');
            rmdir($nested);
            rmdir($config);
            rmdir($path);
        }
    }
}
