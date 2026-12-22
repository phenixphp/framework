<?php

declare(strict_types=1);

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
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

beforeEach(function (): void {
    $this->key = Crypto::generateEncodedKey();
    Config::set('app.key', $this->key);
    Config::set('app.url', 'http://127.0.0.1:1337');
});

function createRequest(string $url): Request
{
    $client = new class () implements Client {
        public function getId(): int
        {
            return 1;
        }

        public function close(): void
        {
        }

        public function isClosed(): bool
        {
            return false;
        }

        public function onClose(\Closure $onClose): void
        {
        }

        public function isEncrypted(): bool
        {
            return false;
        }

        public function getRemoteAddress(): \Amp\Socket\SocketAddress
        {
            return \Amp\Socket\SocketAddress\fromString('127.0.0.1:0');
        }

        public function getLocalAddress(): \Amp\Socket\SocketAddress
        {
            return \Amp\Socket\SocketAddress\fromString('127.0.0.1:0');
        }

        public function getTlsInfo(): ?\Amp\Socket\TlsInfo
        {
            return null;
        }
    };

    return new Request($client, 'GET', Http::new($url));
}

it('generates a URL for a named route', function (): void {
    $route = new Router();
    $route->get('/users', fn (): Response => response()->plain('Ok'))
        ->name('users.index');

    $generator = new UrlGenerator($route);

    $url = $generator->route('users.index');

    expect($url)->toBe('http://127.0.0.1:1337/users');
});

it('keeps the public URL independent from the bind address', function (): void {
    Config::set('app.url', 'https://public.example.com');
    Config::set('app.host', '0.0.0.0');
    Config::set('app.port', 9000);

    $route = new Router();
    $route->get('/events', fn (): Response => response()->plain('Ok'))
        ->name('events.index');

    expect((new UrlGenerator($route))->route('events.index'))
        ->toBe('https://public.example.com/events');
});

it('preserves an explicit public port without adding the bind port', function (): void {
    Config::set('app.url', 'https://public.example.com:8443/base///');
    Config::set('app.port', 9000);

    expect((new UrlGenerator(new Router()))->to('/events'))
        ->toBe('https://public.example.com:8443/base/events');
});

it('generates a URL for a named route using helper', function (): void {
    RouteFacade::get('/users', fn (): Response => response()->plain('Ok'))
        ->name('users.index');

    $url = route('users.index');

    expect($url)->toBe('http://127.0.0.1:1337/users');
});

it('generates a URL with parameter substitution', function (): void {
    $route = new Router();
    $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
        ->name('users.show');

    $generator = new UrlGenerator($route);

    $url = $generator->route('users.show', ['user' => 42]);

    expect($url)->toBe('http://127.0.0.1:1337/users/42');
});

it('generates a URL with multiple parameter substitution', function (): void {
    $route = new Router();
    $route->get('/users/{user}/posts/{post}', fn (): Response => response()->plain('Ok'))
        ->name('users.posts.show');

    $generator = new UrlGenerator($route);

    $url = $generator->route('users.posts.show', ['user' => 5, 'post' => 10]);

    expect($url)->toBe('http://127.0.0.1:1337/users/5/posts/10');
});

it('appends extra parameters as query string', function (): void {
    $route = new Router();
    $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
        ->name('users.show');

    $generator = new UrlGenerator($route);

    $url = $generator->route('users.show', ['user' => 42, 'page' => 2]);

    expect($url)->toBe('http://127.0.0.1:1337/users/42?page=2');
});

it('generates a relative URL when absolute is false', function (): void {
    $route = new Router();
    $route->get('/users/{user}', fn (): Response => response()->plain('Ok'))
        ->name('users.show');

    $generator = new UrlGenerator($route);

    $url = $generator->route('users.show', ['user' => 42], absolute: false);

    expect($url)->toBe('/users/42');
});

it('generates a relative URL with query parameters', function (): void {
    $route = new Router();
    $route->get('/users', fn (): Response => response()->plain('Ok'))
        ->name('users.index');

    $generator = new UrlGenerator($route);

    $url = $generator->route('users.index', ['page' => 3], absolute: false);

    expect($url)->toBe('/users?page=3');
});

it('throws exception for unknown route name', function (): void {
    $route = new Router();
    $generator = new UrlGenerator($route);

    $generator->route('nonexistent');
})->throws(RouteNotFoundException::class, 'Route [nonexistent] not defined.');

it('generates HTTP URL', function (): void {
    $route = new Router();
    $generator = new UrlGenerator($route);

    $url = $generator->to('/dashboard', ['tab' => 'settings']);

    expect($url)->toStartWith('http://')
        ->and($url)->toBe('http://127.0.0.1:1337/dashboard?tab=settings');
});

it('generates HTTP URL using helper', function (): void {
    RouteFacade::get('/dashboard', fn (): Response => response()->plain('Ok'))
        ->name('dashboard');

    $url = url('/dashboard', ['tab' => 'settings']);

    expect($url)->toStartWith('http://')
        ->and($url)->toBe('http://127.0.0.1:1337/dashboard?tab=settings');
});

it('generates a secure HTTPS URL', function (): void {
    $route = new Router();
    $generator = new UrlGenerator($route);

    $url = $generator->secure('/dashboard', ['tab' => 'settings']);

    expect($url)->toStartWith('https://')
        ->and($url)->toBe('https://127.0.0.1:1337/dashboard?tab=settings');
});

it('generates a secure URL without query parameters', function (): void {
    $route = new Router();
    $generator = new UrlGenerator($route);

    $url = $generator->secure('/dashboard');

    expect($url)->toBe('https://127.0.0.1:1337/dashboard');
});

it('generates a signed URL with signature query parameter', function (): void {
    $route = new Router();
    $route->get('/unsubscribe/{user}', fn (): Response => response()->plain('Ok'))
        ->name('unsubscribe');

    $generator = new UrlGenerator($route);

    $url = $generator->signedRoute('unsubscribe', ['user' => 1]);

    expect($url)->toContain('signature=')
        ->and($url)->toStartWith('http://127.0.0.1:1337/unsubscribe/1?signature=');
});

it('generates a signed URL with expiration', function (): void {
    $route = new Router();
    $route->get('/unsubscribe/{user}', fn (): Response => response()->plain('Ok'))
        ->name('unsubscribe');

    $generator = new UrlGenerator($route);

    $url = $generator->signedRoute('unsubscribe', ['user' => 1], expiration: 60);

    expect($url)->toContain('expires=')
        ->and($url)->toContain('signature=');
});

it('generates a temporary signed URL with both expires and signature', function (): void {
    $route = new Router();
    $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
        ->name('download');

    $generator = new UrlGenerator($route);

    $url = $generator->temporarySignedRoute('download', 300, ['file' => 'report']);

    expect($url)->toContain('expires=')
        ->and($url)->toContain('signature=');
});

it('generates a temporary signed URL with DateInterval expiration', function (): void {
    $route = new Router();
    $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
        ->name('download');

    $generator = new UrlGenerator($route);

    $url = $generator->temporarySignedRoute('download', new DateInterval('PT1H'), ['file' => 'doc']);

    expect($url)->toContain('expires=')
        ->and($url)->toContain('signature=');

    // Verify the expiration timestamp is roughly 1 hour from now
    preg_match('/expires=(\d+)/', $url, $matches);
    $expires = (int) $matches[1];

    expect($expires)->toBeGreaterThan(time() + 3500)
        ->and($expires)->toBeLessThanOrEqual(time() + 3600);
});

it('generates a temporary signed URL with DateTimeInterface expiration', function (): void {
    $route = new Router();
    $route->get('/download/{file}', fn (): Response => response()->plain('Ok'))
        ->name('download');

    $generator = new UrlGenerator($route);

    $futureTime = new DateTimeImmutable('+30 minutes');
    $url = $generator->temporarySignedRoute('download', $futureTime, ['file' => 'doc']);

    preg_match('/expires=(\d+)/', $url, $matches);
    $expires = (int) $matches[1];

    expect($expires)->toBe($futureTime->getTimestamp());
});

it('preserves literal parameter text when signing a route', function (): void {
    $routes = new Router();
    $routes->get('/labels/{name}', fn (): Response => response()->plain('Ok'))->name('labels');
    $generator = new UrlGenerator($routes);
    $url = $generator->signedRoute('labels', ['name' => 'Q1 50%?#', 'page' => 2]);

    expect($url)->toContain('/labels/Q1%2050%25%3F%23?page=2&signature=')
        ->and($generator->hasValidSignature(createRequest($url)))->toBeTrue();
});

it('requires a single segment for a named route parameter', function (string $name): void {
    $routes = new Router();
    $routes->get('/labels/{name}', fn (): Response => response()->plain('Ok'))->name('labels');

    expect(fn () => (new UrlGenerator($routes))->route('labels', ['name' => $name]))
        ->toThrow(InvalidArgumentException::class);
})->with(['a/b', '.', '..']);

it('validates a correctly signed URL', function (): void {
    $route = new Router();
    $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
        ->name('verify');

    $generator = new UrlGenerator($route);

    $url = $generator->signedRoute('verify', ['token' => 'abc123']);

    $request = createRequest($url);

    expect($generator->hasValidSignature($request))->toBeTrue();
});

it('rejects a tampered signed URL', function (): void {
    $route = new Router();
    $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
        ->name('verify');

    $generator = new UrlGenerator($route);

    $url = $generator->signedRoute('verify', ['token' => 'abc123']);

    // Tamper with the signature
    $tamperedUrl = preg_replace('/signature=[a-f0-9]+/', 'signature=tampered', $url);

    $request = createRequest($tamperedUrl);

    expect($generator->hasValidSignature($request))->toBeFalse();
});

it('rejects a request with missing signature', function (): void {
    $route = new Router();
    $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
        ->name('verify');

    $generator = new UrlGenerator($route);

    $url = 'http://127.0.0.1:1337/verify/abc123';

    $request = createRequest($url);

    expect($generator->hasValidSignature($request))->toBeFalse();
});

it('rejects an expired signed URL', function (): void {
    $route = new Router();
    $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
        ->name('verify');

    $generator = new UrlGenerator($route);

    // Create a signed URL that expired 10 seconds ago
    $url = $generator->signedRoute('verify', ['token' => 'abc123'], expiration: -10);

    $request = createRequest($url);

    expect($generator->hasValidSignature($request))->toBeFalse();
});

it('accepts a signed URL without expiration', function (): void {
    $route = new Router();
    $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
        ->name('verify');

    $generator = new UrlGenerator($route);

    $url = $generator->signedRoute('verify', ['token' => 'abc123']);

    $request = createRequest($url);

    expect($generator->signatureHasNotExpired($request))->toBeTrue();
});

it('validates signature ignoring specified query parameters', function (): void {
    $route = new Router();
    $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
        ->name('verify');

    $generator = new UrlGenerator($route);

    $url = $generator->signedRoute('verify', ['token' => 'abc123']);

    // Add an extra query parameter that should be ignored
    $urlWithExtra = $url . '&tracking=utm123';

    $request = createRequest($urlWithExtra);

    expect($generator->hasValidSignature($request, ignoreQuery: ['tracking']))->toBeTrue();
});

it('validates signature with closure-based ignore query', function (): void {
    $route = new Router();
    $route->get('/verify/{token}', fn (): Response => response()->plain('Ok'))
        ->name('verify');

    $generator = new UrlGenerator($route);

    $url = $generator->signedRoute('verify', ['token' => 'abc123']);

    $urlWithExtra = $url . '&fbclid=abc&utm_source=email';

    $request = createRequest($urlWithExtra);

    $ignore = fn (): array => ['fbclid', 'utm_source'];

    expect($generator->hasValidSignature($request, ignoreQuery: $ignore))->toBeTrue();
});

it('resolves route names within groups', function (): void {
    $route = new Router();

    $route->name('admin')
        ->prefix('admin')
        ->group(function (Router $inner) {
            $inner->get('users/{user}', fn (): Response => response()->plain('Ok'))
                ->name('users.show');
        });

    $generator = new UrlGenerator($route);

    $url = $generator->route('admin.users.show', ['user' => 7]);

    expect($url)->toBe('http://127.0.0.1:1337/admin/users/7');
});

it('supports BackedEnum as route name', function (): void {
    $route = new Router();
    $route->get('/settings', fn (): Response => response()->plain('Ok'))
        ->name('settings');

    $generator = new UrlGenerator($route);

    $enum = Tests\Unit\Routing\TestRouteName::SETTINGS;

    $url = $generator->route($enum);

    expect($url)->toBe('http://127.0.0.1:1337/settings');
});

class UrlGeneratorTest extends TestCase
{
    public function testRelativeTemporaryUrlWithPatternPassesSignatureValidation(): void
    {
        Config::set('app.key', Crypto::generateEncodedKey());
        $router = new Router();
        $router->get('/items/{id:[0-9]{2}}', fn () => null)->name('items');
        $urls = new UrlGenerator($router);
        $path = $urls->temporarySignedRoute('items', 60, ['id' => 42], absolute: false);
        $request = createRequest("http://localhost{$path}");

        self::assertSame('/items/42', $request->getUri()->getPath());
        self::assertTrue($urls->hasValidSignature($request, absolute: false));
    }

    public function testResolvesAnIntegerBackedEnumAsARouteName(): void
    {
        Config::set('app.key', Crypto::generateEncodedKey());
        $router = new Router();
        $router->get('/zero', fn () => null)->name('0');

        self::assertSame('/zero', (new UrlGenerator($router))->route(NumericRouteName::Zero, absolute: false));
    }
}
