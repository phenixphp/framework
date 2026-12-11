<?php

declare(strict_types=1);

namespace Phenix;

use Amp\Cluster\Cluster;
use Amp\Http\Server\Driver\ConnectionLimitingClientFactory;
use Amp\Http\Server\Driver\ConnectionLimitingServerSocketFactory;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\ExceptionHandler as ExceptionHandlerContract;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Middleware\CompressionMiddleware;
use Amp\Http\Server\Middleware\ExceptionHandlerMiddleware;
use Amp\Http\Server\Middleware\ForwardedHeaderType;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Router;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\Certificate;
use Amp\Socket\ServerTlsContext;
use Amp\Sync\LocalSemaphore;
use Closure;
use League\Container\Container;
use Mockery\LegacyMockInterface;
use Mockery\MockInterface;
use Monolog\Logger;
use Phenix\Concerns\ResolveHost;
use Phenix\Console\Phenix;
use Phenix\Constants\AppMode;
use Phenix\Constants\ServerMode;
use Phenix\Contracts\App as AppContract;
use Phenix\Contracts\Makeable;
use Phenix\Exceptions\RuntimeException;
use Phenix\Facades\Config;
use Phenix\Facades\Route;
use Phenix\Http\Client\HttpClient;
use Phenix\Http\Client\HttpClientTestLogger;
use Phenix\Http\Constants\Protocol;
use Phenix\Http\ErrorHandler as AppErrorHandler;
use Phenix\Http\ExceptionHandler as AppExceptionHandler;
use Phenix\Logging\LoggerFactory;
use Phenix\Packages\PackageManifest;
use Phenix\Packages\PackageRegistry;
use Phenix\Providers\ServiceProvider;
use Phenix\Runtime\Log;
use Phenix\Session\SessionMiddlewareFactory;

use function Amp\async;
use function Amp\trapSignal;
use function count;
use function extension_loaded;
use function is_array;
use function is_string;

class App implements AppContract, Makeable
{
    use ResolveHost;

    protected static string $path;

    protected static Container $container;

    protected string $publicHost;

    protected RequestHandler $router;

    protected Logger $logger;

    protected SocketHttpServer $server;

    protected bool $signalTrapping = true;

    protected AppErrorHandler $errorHandler;

    protected ExceptionHandlerContract $exceptionHandler;

    protected Protocol $protocol = Protocol::HTTP;

    protected AppMode $appMode;

    protected ServerMode $serverMode;

    protected bool $isRunning = false;

    private Closure|null $onStop = null;

    public function __construct(string $path)
    {
        self::$path = $path;
        self::$container = new Container();

        $this->errorHandler = new AppErrorHandler();
        $this->exceptionHandler = new AppExceptionHandler($this->errorHandler);
    }

    public function setup(): void
    {
        self::$container->add(
            Config::getKeyName(),
            \Phenix\Runtime\Config::build(...)
        )->setShared(true);

        self::$container->add(HttpClient::class);
        self::$container->add(HttpClientTestLogger::class)->setShared(true);

        $manifest = new PackageManifest(self::$path);
        self::$container->add(PackageManifest::class, $manifest)->setShared(true);
        self::$container->add(PackageRegistry::class)->setShared(true);

        self::$container->add(Phenix::class)->addMethodCall('registerCommands');

        /** @var array $providers */
        $providers = array_values(array_unique([
            ...Config::get('app.providers', []),
            ...$manifest->providers(),
        ]));

        foreach ($providers as $provider) {
            if (! is_string($provider) || ! class_exists($provider) || ! is_subclass_of($provider, ServiceProvider::class)) {
                $providerName = is_string($provider) ? $provider : get_debug_type($provider);

                throw new RuntimeException("Service provider {$providerName} is invalid.");
            }

            self::$container->addServiceProvider(new $provider());
        }

        $this->serverMode = ServerMode::tryFrom(Config::get('app.server_mode', ServerMode::SINGLE->value)) ?? ServerMode::SINGLE;

        $this->setLogger();
    }

    public function run(): void
    {
        $this->appMode = AppMode::tryFrom(Config::get('app.app_mode', AppMode::DIRECT->value)) ?? AppMode::DIRECT;

        $this->detectProtocol();

        $this->publicHost = $this->resolvePublicHost();

        $this->server = $this->createServer();

        $this->setRouter();

        $this->expose();

        $this->server->start($this->router, $this->errorHandler);

        $this->isRunning = true;

        if ($this->serverMode === ServerMode::CLUSTER && $this->signalTrapping) {
            async(function (): void {
                Cluster::awaitTermination();

                $this->logger->info('Received termination request');

                $this->stop();
            });
        } elseif ($this->signalTrapping) {
            $signal = trapSignal([SIGHUP, SIGINT, SIGQUIT, SIGTERM]);

            $this->logger->info("Caught signal {$signal}, stopping server");

            $this->stop();
        }
    }

    public function stop(): void
    {
        try {
            if ($this->isRunning) {
                $this->server->stop();

                $this->isRunning = false;
            }
        } finally {
            if ($this->onStop !== null) {
                ($this->onStop)();
            }
        }
    }

    public function onStop(Closure $callback): void
    {
        $this->onStop = $callback;
    }

    public static function make(string $key): object
    {
        return self::$container->get($key);
    }

    public static function has(string $key): bool
    {
        return self::$container->has($key);
    }

    public static function fake(string $key, LegacyMockInterface|MockInterface $concrete): void
    {
        self::$container->extend($key)->setConcrete($concrete);
    }

    public static function path(): string
    {
        return self::$path;
    }

    public static function isLocal(): bool
    {
        return Config::get('app.env') === 'local';
    }

    public static function isProduction(): bool
    {
        return Config::get('app.env') === 'production';
    }

    public function swap(string $key, object $concrete): void
    {
        self::$container->extend($key)->setConcrete($concrete);
    }

    public function register(string $key, mixed $concrete = null)
    {
        self::$container->add($key, $concrete);
    }

    public function disableSignalTrapping(): void
    {
        $this->signalTrapping = false;
    }

    protected function setLogger(): void
    {
        /** @var string $channel */
        $channel = Config::get('logging.default', 'file');

        $this->logger = LoggerFactory::make($channel, $this->serverMode);

        $this->register(Log::class, new Log($this->logger));
    }

    protected function setRouter(): void
    {
        $router = new Router($this->server, $this->logger, $this->errorHandler);

        /** @var array $routes */
        $routes = self::$container->get(Route::getKeyName())->toArray();

        foreach ($routes as $route) {
            [$method, $path, $closure, $middlewares] = $route;

            $router->addRoute(
                $method->value,
                $path,
                Middleware\stackMiddleware($closure, ...$middlewares)
            );
        }

        /** @var array $middlewares */
        $middlewares = Config::get('app.middlewares');

        foreach ($middlewares['router'] as $middleware) {
            $router->addMiddleware(new $middleware());
        }

        /** @var array<int, Middleware> $globalMiddlewares */
        $globalMiddlewares = array_map(fn (string $middleware) => new $middleware(), $middlewares['global']);

        $globalMiddlewares[] = SessionMiddlewareFactory::make($this->publicHost);

        $this->router = Middleware\stackMiddleware($router, ...$globalMiddlewares);
    }

    protected function createServer(): SocketHttpServer
    {
        if ($this->serverMode === ServerMode::CLUSTER) {
            return $this->createClusterServer();
        }

        if ($this->appMode === AppMode::PROXIED) {
            /** @var array<int, string> $trustedProxies */
            $trustedProxies = Config::get('app.trusted_proxies', []);

            if (is_array($trustedProxies) && count($trustedProxies) === 0) {
                throw new RuntimeException('Trusted proxies must be an array of IP addresses or CIDRs.');
            }

            return SocketHttpServer::createForBehindProxy(
                logger: $this->logger,
                headerType: ForwardedHeaderType::XForwardedFor,
                trustedProxies: $trustedProxies,
                exceptionHandler: $this->exceptionHandler
            );
        }

        return SocketHttpServer::createForDirectAccess(
            logger: $this->logger,
            exceptionHandler: $this->exceptionHandler
        );
    }

    protected function createClusterServer(): SocketHttpServer
    {
        $middleware = [
            new ExceptionHandlerMiddleware($this->exceptionHandler),
        ];
        $allowedMethods = Middleware\AllowedMethodsMiddleware::DEFAULT_ALLOWED_METHODS;

        if (extension_loaded('zlib')) {
            $middleware[] = new CompressionMiddleware();
        }

        if ($this->appMode === AppMode::PROXIED) {
            /** @var array<int, string> $trustedProxies */
            $trustedProxies = Config::get('app.trusted_proxies', []);

            if (is_array($trustedProxies) && count($trustedProxies) === 0) {
                throw new RuntimeException('Trusted proxies must be an array of IP addresses or CIDRs.');
            }

            $middleware[] = new Middleware\ForwardedMiddleware(ForwardedHeaderType::XForwardedFor, $trustedProxies);

            return new SocketHttpServer(
                logger: $this->logger,
                serverSocketFactory: Cluster::getServerSocketFactory(),
                clientFactory: new SocketClientFactory(logger: $this->logger),
                middleware: $middleware,
                allowedMethods: $allowedMethods,
            );
        }

        $connectionLimit = 1000;
        $connectionLimitPerIp = 10;

        $serverSocketFactory = new ConnectionLimitingServerSocketFactory(
            semaphore: new LocalSemaphore($connectionLimit),
            socketServerFactory: Cluster::getServerSocketFactory(),
        );

        $clientFactory = new ConnectionLimitingClientFactory(
            clientFactory: new SocketClientFactory(logger: $this->logger),
            logger: $this->logger,
            connectionsPerIpLimit: $connectionLimitPerIp,
        );

        return new SocketHttpServer(
            logger: $this->logger,
            serverSocketFactory: $serverSocketFactory,
            clientFactory: $clientFactory,
            middleware: $middleware,
            allowedMethods: $allowedMethods,
        );
    }

    protected function expose(): void
    {
        $host = $this->resolveBindHost();
        $port = $this->resolveBindPort();

        $address = str_contains($host, ':') && ! str_starts_with($host, '[')
            ? "[{$host}]:{$port}"
            : "{$host}:{$port}";

        $plainBindContext = (new BindContext())->withTcpNoDelay();

        if ($this->protocol === Protocol::HTTPS) {
            /** @var string|null $certPath */
            $certPath = Config::get('app.cert_path');

            $tlsBindContext = $plainBindContext->withTlsContext(
                (new ServerTlsContext())->withDefaultCertificate(new Certificate($certPath))
            );

            $this->server->expose($address, $tlsBindContext);

            return;
        }

        $this->server->expose($address, $plainBindContext);
    }

    protected function detectProtocol(): void
    {
        /** @var string|null $certPath */
        $certPath = Config::get('app.cert_path');

        $this->protocol = $certPath !== null && $certPath !== '' ? Protocol::HTTPS : Protocol::HTTP;
    }
}
