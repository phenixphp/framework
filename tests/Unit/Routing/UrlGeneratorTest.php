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

    public function testGeneratesAURLForANamedRoute(): void
    {
        $route = new Router();
        $route->get('/users', fn (): Response => response()->plain('Ok'))
            ->name('users.index');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.index');

        $this->assertSame('http://127.0.0.1:1337/users', $url);
    }

    public function testKeepsThePublicURLIndependentFromTheBindAddress(): void
    {
        Config::set('app.url', 'https://public.example.com');
        Config::set('app.host', '0.0.0.0');
        Config::set('app.port', 9000);

        $route = new Router();
        $route->get('/events', fn (): Response => response()->plain('Ok'))
            ->name('events.index');

        $this->assertSame('https://public.example.com/events', (new UrlGenerator($route))->route('events.index'));
    }

    public function testPreservesAnExplicitPublicPortWithoutAddingTheBindPort(): void
    {
        Config::set('app.url', 'https://public.example.com:8443/base///');
        Config::set('app.port', 9000);

        $this->assertSame('https://public.example.com:8443/base/events', (new UrlGenerator(new Router()))->to('/events'));
    }

    public function testGeneratesAURLForANamedRouteUsingHelper(): void
    {
        RouteFacade::get('/users', fn (): Response => response()->plain('Ok'))
            ->name('users.index');

        $url = route('users.index');

        $this->assertSame('http://127.0.0.1:1337/users', $url);
    }

    public function testGeneratesAURLWithParameterSubstitution(): void
    {
        $route = new Router();
        $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
            ->name('users.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.show', ['user' => 42]);

        $this->assertSame('http://127.0.0.1:1337/users/42', $url);
    }

    public function testGeneratesAURLWithMultipleParameterSubstitution(): void
    {
        $route = new Router();
        $route->get('/users/{user}/posts/{post}', fn (): Response => response()->plain('Ok'))
            ->name('users.posts.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.posts.show', ['user' => 5, 'post' => 10]);

        $this->assertSame('http://127.0.0.1:1337/users/5/posts/10', $url);
    }

    public function testAppendsExtraParametersAsQueryString(): void
    {
        $route = new Router();
        $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
            ->name('users.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.show', ['user' => 42, 'page' => 2]);

        $this->assertSame('http://127.0.0.1:1337/users/42?page=2', $url);
    }

    public function testGeneratesARelativeURLWhenAbsoluteIsFalse(): void
    {
        $route = new Router();
        $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
            ->name('users.show');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.show', ['user' => 42], absolute: false);

        $this->assertSame('/users/42', $url);
    }

    public function testGeneratesARelativeURLWithQueryParameters(): void
    {
        $route = new Router();
        $route->get('/users', fn (): Response => response()->plain('Ok'))
            ->name('users.index');

        $generator = new UrlGenerator($route);

        $url = $generator->route('users.index', ['page' => 3], absolute: false);

        $this->assertSame('/users?page=3', $url);
    }

    public function testThrowsExceptionForUnknownRouteName(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('Route [nonexistent] not defined.');
        $generator->route('nonexistent');
    }

    public function testGeneratesHTTPURL(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $url = $generator->to('/dashboard', ['tab' => 'settings']);

        $this->assertStringStartsWith('http://', $url);
        $this->assertSame('http://127.0.0.1:1337/dashboard?tab=settings', $url);
    }

    public function testGeneratesHTTPURLUsingHelper(): void
    {
        RouteFacade::get('/dashboard', fn (): Response => response()->plain('Ok'))
            ->name('dashboard');

        $url = url('/dashboard', ['tab' => 'settings']);

        $this->assertStringStartsWith('http://', $url);
        $this->assertSame('http://127.0.0.1:1337/dashboard?tab=settings', $url);
    }

    public function testGeneratesASecureHTTPSURL(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $url = $generator->secure('/dashboard', ['tab' => 'settings']);

        $this->assertStringStartsWith('https://', $url);
        $this->assertSame('https://127.0.0.1:1337/dashboard?tab=settings', $url);
    }

    public function testGeneratesASecureURLWithoutQueryParameters(): void
    {
        $route = new Router();
        $generator = new UrlGenerator($route);

        $url = $generator->secure('/dashboard');

        $this->assertSame('https://127.0.0.1:1337/dashboard', $url);
    }

    public function testGeneratesASignedURLWithSignatureQueryParameter(): void
    {
        $route = new Router();
        $route->get('/unsubscribe/{user}', fn (): Response => response()->plain('Ok'))
            ->name('unsubscribe');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('unsubscribe', ['user' => 1]);

        $this->assertStringContainsString('signature=', $url);
        $this->assertStringStartsWith('http://127.0.0.1:1337/unsubscribe/1?signature=', $url);
    }

    public function testGeneratesASignedURLWithExpiration(): void
    {
        $route = new Router();
        $route->get('/unsubscribe/{user}', fn (): Response => response()->plain('Ok'))
            ->name('unsubscribe');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('unsubscribe', ['user' => 1], expiration: 60);

        $this->assertStringContainsString('expires=', $url);
        $this->assertStringContainsString('signature=', $url);
    }

    public function testGeneratesATemporarySignedURLWithBothExpiresAndSignature(): void
    {
        $route = new Router();
        $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
            ->name('download');

        $generator = new UrlGenerator($route);

        $url = $generator->temporarySignedRoute('download', 300, ['file' => 'report']);

        $this->assertStringContainsString('expires=', $url);
        $this->assertStringContainsString('signature=', $url);
    }

    public function testGeneratesATemporarySignedURLWithDateIntervalExpiration(): void
    {
        $route = new Router();
        $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
            ->name('download');

        $generator = new UrlGenerator($route);

        $url = $generator->temporarySignedRoute('download', new DateInterval('PT1H'), ['file' => 'doc']);

        $this->assertStringContainsString('expires=', $url);
        $this->assertStringContainsString('signature=', $url);

        // Verify the expiration timestamp is roughly 1 hour from now
        preg_match('/expires=(\d+)/', $url, $matches);
        $expires = (int) $matches[1];

        $this->assertGreaterThan(time() + 3500, $expires);
        $this->assertLessThanOrEqual(time() + 3600, $expires);
    }

    public function testGeneratesATemporarySignedURLWithDateTimeInterfaceExpiration(): void
    {
        $route = new Router();
        $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
            ->name('download');

        $generator = new UrlGenerator($route);

        $futureTime = new DateTimeImmutable('+30 minutes');
        $url = $generator->temporarySignedRoute('download', $futureTime, ['file' => 'doc']);

        preg_match('/expires=(\d+)/', $url, $matches);
        $expires = (int) $matches[1];

        $this->assertSame($futureTime->getTimestamp(), $expires);
    }

    public function testPreservesLiteralParameterTextWhenSigningARoute(): void
    {
        $routes = new Router();
        $routes->get('/labels/{name}', fn (): Response => response()->plain('Ok'))->name('labels');
        $generator = new UrlGenerator($routes);
        $url = $generator->signedRoute('labels', ['name' => 'Q1 50%?#', 'page' => 2]);

        $this->assertStringContainsString('/labels/Q1%2050%25%3F%23?page=2&signature=', $url);
        $this->assertTrue($generator->hasValidSignature($this->createRequest($url)));
    }

    /** @dataProvider invalidPathSegments */
    public function testRequiresASingleSegmentForANamedRouteParameter(string $name): void
    {
        $routes = new Router();
        $routes->get('/labels/{name}', fn (): Response => response()->plain('Ok'))->name('labels');

        $this->expectException(InvalidArgumentException::class);
        (new UrlGenerator($routes))->route('labels', ['name' => $name]);
    }

    public function testValidatesACorrectlySignedURL(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        $request = $this->createRequest($url);

        $this->assertTrue($generator->hasValidSignature($request));
    }

    public function testRejectsATamperedSignedURL(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        // Tamper with the signature
        $tamperedUrl = preg_replace('/signature=[a-f0-9]+/', 'signature=tampered', $url);

        $request = $this->createRequest($tamperedUrl);

        $this->assertFalse($generator->hasValidSignature($request));
    }

    public function testRejectsARequestWithMissingSignature(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = 'http://127.0.0.1:1337/verify/abc123';

        $request = $this->createRequest($url);

        $this->assertFalse($generator->hasValidSignature($request));
    }

    public function testRejectsAnExpiredSignedURL(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        // Create a signed URL that expired 10 seconds ago
        $url = $generator->signedRoute('verify', ['token' => 'abc123'], expiration: -10);

        $request = $this->createRequest($url);

        $this->assertFalse($generator->hasValidSignature($request));
    }

    public function testAcceptsASignedURLWithoutExpiration(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        $request = $this->createRequest($url);

        $this->assertTrue($generator->signatureHasNotExpired($request));
    }

    public function testValidatesSignatureIgnoringSpecifiedQueryParameters(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        // Add an extra query parameter that should be ignored
        $urlWithExtra = $url . '&tracking=utm123';

        $request = $this->createRequest($urlWithExtra);

        $this->assertTrue($generator->hasValidSignature($request, ignoreQuery: ['tracking']));
    }

    public function testValidatesSignatureWithClosureBasedIgnoreQuery(): void
    {
        $route = new Router();
        $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
            ->name('verify');

        $generator = new UrlGenerator($route);

        $url = $generator->signedRoute('verify', ['token' => 'abc123']);

        $urlWithExtra = $url . '&fbclid=abc&utm_source=email';

        $request = $this->createRequest($urlWithExtra);

        $ignore = fn (): array => ['fbclid', 'utm_source'];

        $this->assertTrue($generator->hasValidSignature($request, ignoreQuery: $ignore));
    }

    public function testResolvesRouteNamesWithinGroups(): void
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

        $this->assertSame('http://127.0.0.1:1337/admin/users/7', $url);
    }

    public function testSupportsBackedEnumAsRouteName(): void
    {
        $route = new Router();
        $route->get('/settings', fn (): Response => response()->plain('Ok'))
            ->name('settings');

        $generator = new UrlGenerator($route);

        $enum = TestRouteName::SETTINGS;

        $url = $generator->route($enum);

        $this->assertSame('http://127.0.0.1:1337/settings', $url);
    }

    public function testRelativeTemporaryUrlWithPatternPassesSignatureValidation(): void
    {
        $router = new Router();
        $router->get('/items/{id:[0-9]{2}(?=\.json)}.json', fn (): null => null)->name('items');
        $urls = new UrlGenerator($router);
        $path = $urls->temporarySignedRoute('items', 60, ['id' => 42], absolute: false);
        $request = $this->createRequest("http://localhost{$path}");

        $this->assertSame('/items/42.json', $request->getUri()->getPath());
        $this->assertTrue($urls->hasValidSignature($request, absolute: false));
    }

    public function testResolvesAnIntegerBackedEnumAsARouteName(): void
    {
        $router = new Router();
        $router->get('/zero', fn (): null => null)->name('0');

        $this->assertSame('/zero', (new UrlGenerator($router))->route(NumericRouteName::Zero, absolute: false));
    }

    public static function invalidPathSegments(): array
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
