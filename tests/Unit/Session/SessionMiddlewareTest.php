<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Session\Session as ServerSession;
use Amp\Redis\Connection\RedisLink;
use Amp\Redis\Protocol\RedisResponse;
use Amp\Redis\RedisClient;
use InvalidArgumentException;
use League\Uri\Http;
use Phenix\App;
use Phenix\Database\Constants\Connection;
use Phenix\Http\Session;
use Phenix\Redis\ClientWrapper;
use Phenix\Runtime\Config;
use Phenix\Session\Constants\Driver;
use Phenix\Session\Constants\SameSite;
use Phenix\Session\SessionConfig;
use Phenix\Session\SessionMiddlewareFactory;
use Phenix\Util\Date;
use PHPUnit\Framework\TestCase;
use Throwable;

class SessionMiddlewareTest extends TestCase
{
    public function test_partial_configuration_uses_defaults(): void
    {
        $this->configure(['lifetime' => '0002']);
        $config = new SessionConfig();

        self::assertSame(2, $config->lifetime());
        self::assertSame(Driver::LOCAL, $config->driver());
        self::assertSame(SameSite::LAX, $config->sameSite());
        self::assertNull($config->domain());
    }

    /** @dataProvider invalidConfiguration */
    public function test_invalid_configuration_fails_at_startup(array $settings, string $key): void
    {
        $this->configure($settings);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("session.{$key}");

        SessionMiddlewareFactory::make('example.test');
    }

    public static function invalidConfiguration(): iterable
    {
        yield [['driver' => 'unknown'], 'driver'];
        yield [['lifetime' => 0], 'lifetime'];
        yield [['lifetime' => -1], 'lifetime'];
        yield [['lifetime' => 1.5], 'lifetime'];
        yield [['lifetime' => (string) PHP_INT_MAX], 'lifetime'];
        yield [['same_site' => 'unknown'], 'same_site'];
        yield [['same_site' => 'None'], 'same_site'];
    }

    public function test_cookie_expires_relative_to_each_response_and_clear_expires_it_immediately(): void
    {
        $this->configure([
            'lifetime' => '2',
            'http_only' => false,
            'secure' => true,
            'same_site' => 'None',
            'path' => '/notes',
            'cookie_name' => 'notes_session',
        ]);

        Date::setTestNow('2026-12-22 12:00:00 UTC');

        try {
            $middleware = SessionMiddlewareFactory::make('example.test');

            $first = $middleware->handleRequest($this->request(), $this->handler(function (Session $session): void {
                $session->put('note', 'saved');
            }));

            $cookie = $first->getCookie('notes_session');

            self::assertNotNull($cookie);

            $attributes = $cookie->getAttributes();

            self::assertSame('12:02:00', $attributes->getExpiry()?->format('H:i:s'));
            self::assertSame('example.test', $attributes->getDomain());
            self::assertSame('/notes', $attributes->getPath());
            self::assertSame('None', $attributes->getSameSite());
            self::assertFalse($attributes->isHttpOnly());
            self::assertTrue($attributes->isSecure());

            $header = "notes_session={$cookie->getValue()}";
            $second = $middleware->handleRequest($this->request($header), $this->handler(function (Session $session): void {
                self::assertSame('saved', $session->get('note'));
                $session->put('note', 'updated');
                Date::setTestNow('2026-12-22 12:05:00 UTC');
            }));

            self::assertSame('12:07:00', $second->getCookie('notes_session')?->getAttributes()->getExpiry()?->format('H:i:s'));

            $isolated = $middleware->handleRequest($this->request(), $this->handler(function (Session $session): void {
                self::assertNull($session->get('note'));
            }));

            self::assertNull($isolated->getCookie('notes_session'));

            $cleared = $middleware->handleRequest($this->request($header), $this->handler(function (Session $session): void {
                self::assertSame('updated', $session->get('note'));
                $session->clear();
            }));

            self::assertSame('', $cleared->getCookie('notes_session')?->getValue());
            self::assertSame(0, $cleared->getCookie('notes_session')?->getAttributes()->getExpiry()?->getTimestamp());

            $middleware->handleRequest($this->request($header), $this->handler(function (Session $session): void {
                self::assertNull($session->get('note'));
            }));
        } finally {
            Date::setTestNow();
        }
    }

    public function test_redis_connection_persists_data_and_renews_the_configured_ttl(): void
    {
        $app = $this->configure(['driver' => 'redis', 'connection' => 'sessions', 'lifetime' => 2]);
        $link = $this->createMock(RedisLink::class);
        $values = [];
        $commands = [];
        $link->method('execute')->willReturnCallback(function (string $command, array $parameters) use (&$values, &$commands): RedisResponse {
            $commands[] = [$command, $parameters];
            $key = $parameters[0];

            if ($command === 'set') {
                $values[$key] = $parameters[1];
            }

            $response = $this->createStub(RedisResponse::class);
            $response->method('unwrap')->willReturn($command === 'get' ? ($values[$key] ?? null) : 1);

            return $response;
        });
        $app->register(Connection::redis('sessions'), new ClientWrapper(new RedisClient($link)));

        $response = SessionMiddlewareFactory::make('example.test')->handleRequest(
            $this->request(),
            $this->handler(static function (Session $session): void {
                $session->put('note', 'saved');
            }),
        );
        $id = $response->getCookie('phenix_session')?->getValue();

        self::assertNotNull($id);

        $key = "session:{$id}";

        SessionMiddlewareFactory::make('example.test')->handleRequest(
            $this->request("phenix_session={$id}"),
            $this->handler(static function (Session $session): void {
                self::assertSame('saved', $session->get('note'));
            }),
        );

        self::assertSame(['set', [$key, $values[$key], 'EX', 120]], $commands[0]);
        self::assertSame(['get', [$key]], $commands[1]);
        self::assertSame(['expire', [$key, 120]], $commands[2]);
    }

    public function test_handler_failure_releases_its_request_locks(): void
    {
        $this->configure([]);
        $middleware = SessionMiddlewareFactory::make('example.test');
        $error = new InvalidArgumentException('handler failed');
        $request = $this->request();
        $session = null;

        try {
            $middleware->handleRequest($request, $this->handler(function (Session $current) use (&$session, $error): void {
                $session = $current;
                $session->lock();

                throw $error;
            }));

            self::fail('Expected the handler to throw.');
        } catch (Throwable $caught) {
            self::assertSame($error, $caught);
        }

        self::assertInstanceOf(Session::class, $session);
        self::assertFalse($session->isLocked());
    }

    private function configure(array $settings): App
    {
        $app = new App(__DIR__);
        $app->register(Config::class, new Config(['session' => $settings]));

        return $app;
    }

    private function request(string|null $cookie = null): Request
    {
        return new Request(
            $this->createMock(Client::class),
            'GET',
            Http::new('https://example.test/notes'),
            $cookie === null ? [] : ['cookie' => $cookie],
        );
    }

    private function handler(callable $callback): ClosureRequestHandler
    {
        return new ClosureRequestHandler(static function (Request $request) use ($callback): Response {
            $callback(new Session($request->getAttribute(ServerSession::class)));

            return new Response();
        });
    }
}
