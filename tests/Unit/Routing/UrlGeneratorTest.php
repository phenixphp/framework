<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use League\Uri\Http;
use Phenix\Facades\Config;
use Phenix\Facades\Crypto;
use Phenix\Facades\Route as RouteFacade;
use Phenix\Http\Response;
use Phenix\Routing\Exceptions\RouteNotFoundException;
use Phenix\Routing\Router;
use Phenix\Routing\UrlGenerator;
use Tests\TestCase;
use Tests\Unit\Routing\Internal\NumericRouteName;

class UrlGeneratorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('app.key', Crypto::generateEncodedKey());
        Config::set('app.url', 'http://127.0.0.1:1337');
    }

    public function test_generates_a_url_for_a_named_route(): void
    {
        $route = new Router();
        $route->get('/users', fn (): Response => response()->plain('Ok'))
            ->name('users.index');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.index');

        self::assertSame('http://127.0.0.1:1337/users', $url);
    }

    public function test_keeps_the_public_url_independent_from_the_bind_address(): void
    {
        Config::set('app.url', 'https://public.example.com');
        Config::set('app.host', '0.0.0.0');
        Config::set('app.port', 9000);

        $route = new Router();
        $route->get('/events', fn (): Response => response()->plain('Ok'))
            ->name('events.index');

        self::assertSame('https://public.example.com/events', (new UrlGenerator($route))->route('events.index'));
    }

    public function test_preserves_an_explicit_public_port_without_adding_the_bind_port(): void
    {
        Config::set('app.url', 'https://public.example.com:8443/base///');
        Config::set('app.port', 9000);

        self::assertSame('https://public.example.com:8443/base/events', (new UrlGenerator(new Router()))->to('/events'));
    }

    public function test_generates_a_url_for_a_named_route_using_helper(): void
    {
        RouteFacade::get('/users', fn (): Response => response()->plain('Ok'))
            ->name('users.index');

        $url = route('users.index');

        self::assertSame('http://127.0.0.1:1337/users', $url);
    }

    public function test_generates_a_url_with_parameter_substitution(): void
    {
        $route = new Router();
        $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
            ->name('users.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.show', ['user' => 42]);

        self::assertSame('http://127.0.0.1:1337/users/42', $url);
    }

    public function test_generates_a_url_with_multiple_parameter_substitution(): void
    {
        $route = new Router();
        $route->get('/users/{user}/posts/{post}', fn (): Response => response()->plain('Ok'))
            ->name('users.posts.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.posts.show', ['user' => 5, 'post' => 10]);

        self::assertSame('http://127.0.0.1:1337/users/5/posts/10', $url);
    }

    public function test_appends_extra_parameters_as_query_string(): void
    {
        $route = new Router();
        $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
            ->name('users.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.show', ['user' => 42, 'page' => 2]);

        self::assertSame('http://127.0.0.1:1337/users/42?page=2', $url);
    }

    public function test_generates_a_relative_url_when_absolute_is_false(): void
    {
        $route = new Router();
        $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
            ->name('users.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.show', ['user' => 42], absolute: false);

        self::assertSame('/users/42', $url);
    }

    public function test_generates_a_relative_url_with_query_parameters(): void
    {
        $route = new Router();
        $route->get('/users', fn (): Response => response()->plain('Ok'))
            ->name('users.index');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.index', ['page' => 3], absolute: false);

        self::assertSame('/users?page=3', $url);
    }

    public function test_throws_exception_for_unknown_route_name(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('Route [nonexistent] not defined.');
        $generator->route('nonexistent');
    }

    public function test_generates_http_url(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $url = $generator->to('/dashboard', ['tab' => 'settings']);

        self::assertStringStartsWith('http://', $url);
        self::assertSame('http://127.0.0.1:1337/dashboard?tab=settings', $url);
    }

    public function test_generates_http_url_using_helper(): void
    {
        RouteFacade::get('/dashboard', fn (): Response => response()->plain('Ok'))
            ->name('dashboard');

        $url = url('/dashboard', ['tab' => 'settings']);

        self::assertStringStartsWith('http://', $url);
        self::assertSame('http://127.0.0.1:1337/dashboard?tab=settings', $url);
    }

    public function test_generates_a_secure_https_url(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $url = $generator->secure('/dashboard', ['tab' => 'settings']);

        self::assertStringStartsWith('https://', $url);
        self::assertSame('https://127.0.0.1:1337/dashboard?tab=settings', $url);
    }

    public function test_generates_a_secure_url_without_query_parameters(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $url = $generator->secure('/dashboard');

        self::assertSame('https://127.0.0.1:1337/dashboard', $url);
    }

    public function test_generates_a_signed_url_with_signature_query_parameter(): void
    {
        $route = new Router();
        $route->get('/unsubscribe/{user}', fn (): Response => response()->plain('Ok'))
            ->name('unsubscribe');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('unsubscribe', ['user' => 1]);

        self::assertStringContainsString('signature=', $url);
        self::assertStringStartsWith('http://127.0.0.1:1337/unsubscribe/1?signature=', $url);
    }

    public function test_generates_a_signed_url_with_expiration(): void
    {
        $route = new Router();
        $route->get('/unsubscribe/{user}', fn (): Response => response()->plain('Ok'))
            ->name('unsubscribe');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('unsubscribe', ['user' => 1], expiration: 60);

        self::assertStringContainsString('expires=', $url);
        self::assertStringContainsString('signature=', $url);
    }

    public function test_generates_a_temporary_signed_url_with_both_expires_and_signature(): void
    {
        $route = new Router();
        $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
            ->name('download');

        $generator = new UrlGenerator($route);

        $url = $generator->temporarySignedRoute('download', 300, ['file' => 'report']);

        self::assertStringContainsString('expires=', $url);
        self::assertStringContainsString('signature=', $url);
    }

    public function test_generates_a_temporary_signed_url_with_date_interval_expiration(): void
    {
        $route = new Router();
        $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
            ->name('download');

        $generator = new UrlGenerator($route);

        $url = $generator->temporarySignedRoute('download', new DateInterval('PT1H'), ['file' => 'doc']);

        self::assertStringContainsString('expires=', $url);
        self::assertStringContainsString('signature=', $url);

        // Verify the expiration timestamp is roughly 1 hour from now
        preg_match('/expires=(\d+)/', $url, $matches);
        $expires = (int) $matches[1];

        self::assertGreaterThan(time() + 3500, $expires);
        self::assertLessThanOrEqual(time() + 3600, $expires);
    }

    public function test_generates_a_temporary_signed_url_with_date_time_interface_expiration(): void
    {
        $route = new Router();
        $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
            ->name('download');

        $generator = new UrlGenerator($route);

        $futureTime = new DateTimeImmutable('+30 minutes');
        $url = $generator->temporarySignedRoute('download', $futureTime, ['file' => 'doc']);

        preg_match('/expires=(\d+)/', $url, $matches);
        $expires = (int) $matches[1];

        self::assertSame($futureTime->getTimestamp(), $expires);
    }

    public function test_preserves_literal_parameter_text_when_signing_a_route(): void
    {
        $routes = new Router();
        $routes->get('/labels/{name}', fn (): Response => response()->plain('Ok'))->name('labels');
        $generator = new UrlGenerator($routes);
        $url = $generator->signedRoute('labels', ['name' => 'Q1 50%?#', 'page' => 2]);

        self::assertStringContainsString('/labels/Q1%2050%25%3F%23?page=2&signature=', $url);
        self::assertTrue($generator->hasValidSignature($this->createRequest($url)));
    }

    /** @dataProvider invalid_path_segments */
    public function test_requires_a_single_segment_for_a_named_route_parameter(string $name): void
    {
        $routes = new Router();
        $routes->get('/labels/{name}', fn (): Response => response()->plain('Ok'))->name('labels');

        $this->expectException(InvalidArgumentException::class);
        (new UrlGenerator($routes))->route('labels', ['name' => $name]);
    }

    public function test_validates_a_correctly_signed_url(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        $request = $this->createRequest($url);

        self::assertTrue($generator->hasValidSignature($request));
    }

    public function test_rejects_a_tampered_signed_url(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        // Tamper with the signature
        $tamperedUrl = preg_replace('/signature=[a-f0-9]+/', 'signature=tampered', $url);

        $request = $this->createRequest($tamperedUrl);

        self::assertFalse($generator->hasValidSignature($request));
    }

    public function test_rejects_a_request_with_missing_signature(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = 'http://127.0.0.1:1337/verify/abc123';

        $request = $this->createRequest($url);

        self::assertFalse($generator->hasValidSignature($request));
    }

    public function test_rejects_an_expired_signed_url(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        // Create a signed URL that expired 10 seconds ago
        $url = $generator->signedRoute('verify', ['token' => 'abc123'], expiration: -10);

        $request = $this->createRequest($url);

        self::assertFalse($generator->hasValidSignature($request));
    }

    public function test_accepts_a_signed_url_without_expiration(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        $request = $this->createRequest($url);

        self::assertTrue($generator->signatureHasNotExpired($request));
    }

    public function test_validates_signature_ignoring_specified_query_parameters(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        // Add an extra query parameter that should be ignored
        $urlWithExtra = $url . '&tracking=utm123';

        $request = $this->createRequest($urlWithExtra);

        self::assertTrue($generator->hasValidSignature($request, ignoreQuery: ['tracking']));
    }

    public function test_validates_signature_with_closure_based_ignore_query(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        $urlWithExtra = $url . '&fbclid=abc&utm_source=email';

        $request = $this->createRequest($urlWithExtra);

        $ignore = fn (): array => ['fbclid', 'utm_source'];

        self::assertTrue($generator->hasValidSignature($request, ignoreQuery: $ignore));
    }

    public function test_resolves_route_names_within_groups(): void
    {
        $route = new Router();

        $route->name('admin')
            ->prefix('admin')
            ->group(function (Router $inner) {
                $inner->get('users/{user}', fn (): Response => response()->plain('Ok'))
                    ->name('users.show');
            });

        $generator = new UrlGenerator($route);

        $url = $generator->route('admin.users.show', ['user' => 7]);

        self::assertSame('http://127.0.0.1:1337/admin/users/7', $url);
    }

    public function test_supports_backed_enum_as_route_name(): void
    {
        $route = new Router();
        $route->get('/settings', fn (): Response => response()->plain('Ok'))
            ->name('settings');

        $generator = new UrlGenerator($route);

        $enum = TestRouteName::SETTINGS;

        $url = $generator->route($enum);

        self::assertSame('http://127.0.0.1:1337/settings', $url);
    }

    public function test_relative_temporary_url_with_pattern_passes_signature_validation(): void
    {
        $router = new Router();
        $router->get('/items/{id:[0-9]{2}}', fn () => null)->name('items');
        $urls = new UrlGenerator($router);
        $path = $urls->temporarySignedRoute('items', 60, ['id' => 42], absolute: false);
        $request = $this->createRequest("http://localhost{$path}");

        self::assertSame('/items/42', $request->getUri()->getPath());
        self::assertTrue($urls->hasValidSignature($request, absolute: false));
    }

    public function test_resolves_an_integer_backed_enum_as_a_route_name(): void
    {
        $router = new Router();
        $router->get('/zero', fn () => null)->name('0');

        self::assertSame('/zero', (new UrlGenerator($router))->route(NumericRouteName::Zero, absolute: false));
    }

    public static function invalid_path_segments(): array
    {
        return [
            'slash' => ['a/b'],
            'dot' => ['.'],
            'dot-dot' => ['..'],
        ];
    }

    private function createRequest(string $url): Request
    {
        return new Request($this->createMock(Client::class), 'GET', Http::new($url));
    }
}
