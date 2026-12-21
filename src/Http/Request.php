<?php

declare(strict_types=1);

namespace Phenix\Http;

use Amp\ByteStream\ReadableStream;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\FormParser\BufferedFile;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\RequestBody;
use Amp\Http\Server\Router;
use Amp\Http\Server\Session\Session as ServerSession;
use League\Uri\Components\Query;
use Phenix\Contracts\Arrayable;
use Phenix\Http\Constants\ContentType;
use Phenix\Http\Constants\RequestMode;
use Phenix\Http\Contracts\BodyParser;
use Phenix\Http\Requests\Concerns\HasCookies;
use Phenix\Http\Requests\Concerns\HasHeaders;
use Phenix\Http\Requests\Concerns\HasQueryParameters;
use Phenix\Http\Requests\Concerns\HasTrailers;
use Phenix\Http\Requests\Concerns\HasUser;
use Phenix\Http\Requests\FormParser;
use Phenix\Http\Requests\JsonParser;
use Phenix\Http\Requests\RouteAttributes;
use Phenix\Http\Requests\StreamParser;
use Psr\Http\Message\UriInterface;

class Request implements Arrayable
{
    use HasUser;
    use HasHeaders;
    use HasCookies;
    use HasTrailers;
    use HasQueryParameters;

    protected const DEFAULT_BODY_SIZE_LIMIT = 120 * 1024 * 1024;

    protected BodyParser|null $body;

    protected readonly Query $query;

    protected readonly RouteAttributes|null $routeAttributes;

    protected Session|null $session;

    protected Ip|null $ip;

    public function __construct(
        protected ServerRequest $request
    ) {
        $routeAttributes = [];
        $this->session = null;

        if ($request->hasAttribute(Router::class)) {
            $routeAttributes = $request->getAttribute(Router::class);
        }

        if ($request->hasAttribute(ServerSession::class)) {
            $this->session = new Session($request->getAttribute(ServerSession::class));
        }

        $this->query = Query::fromUri($request->getUri());
        $this->routeAttributes = new RouteAttributes($routeAttributes);
        $this->body = null;
    }

    public function getClient(): Client
    {
        return $this->request->getClient();
    }

    public function getProtocolVersion(): string
    {
        return $this->request->getProtocolVersion();
    }

    public function getBody(): RequestBody
    {
        return $this->request->getBody();
    }

    public function setBody(ReadableStream|string $body): void
    {
        $this->request->setBody($body);
        $this->body = null;
    }

    public function getMethod(): string
    {
        return $this->request->getMethod();
    }

    public function getUri(): UriInterface
    {
        return $this->request->getUri();
    }

    public function isIdempotent(): bool
    {
        return $this->request->isIdempotent();
    }

    public function route(string|null $key = null, string|int|null $default = null): RouteAttributes|string|int|null
    {
        if ($key !== null) {
            return $this->routeAttributes->get($key, $default);
        }

        return $this->routeAttributes;
    }

    public function query(string|null $key = null, array|string|int|null $default = null): Query|array|string|int|null
    {
        if ($key !== null) {
            return $this->query->parameter($key) ?? $default;
        }

        return $this->query;
    }

    public function body(string|null $key = null, array|string|int|null $default = null): BodyParser|BufferedFile|array|string|int|float|bool|null
    {
        $body = $this->bodyParser();

        if ($key !== null) {
            return $body->get($key, $default);
        }

        return $body;
    }

    public function session(string|null $key = null, array|string|int|null $default = null): Session|array|string|int|null
    {
        if ($key !== null) {
            return $this->session?->get($key, $default);
        }

        return $this->session;
    }

    public function ip(): Ip
    {
        return $this->ip ??= Ip::make($this->request);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $parser = $this->bodyParser();

        if ($parser->has($key) && ! $parser->hasFile($key)) {
            return $parser->get($key);
        }

        return $this->query->parameter($key) ?? $default;
    }

    public function file(string $key): BufferedFile|null
    {
        return $this->bodyParser()->getFile($key);
    }

    public function all(): array
    {
        return $this->bodyParser()->toArray() + $this->query->parameters();
    }

    public function toArray(): array
    {
        return $this->bodyParser()->toArray();
    }

    protected function mode(): RequestMode
    {
        return RequestMode::BUFFERED;
    }

    protected function bodySizeLimit(): int
    {
        return self::DEFAULT_BODY_SIZE_LIMIT;
    }

    protected function fieldCountLimit(): int|null
    {
        return null;
    }

    protected function bodyParser(): BodyParser
    {
        return $this->body ??= $this->getParser();
    }

    protected function getParser(): BodyParser
    {
        $contentType = ContentType::fromValue($this->request->getHeader('content-type'));

        if ($contentType === ContentType::JSON) {
            return JsonParser::fromRequest($this->request, [
                'body_size_limit' => $this->bodySizeLimit(),
            ]);
        }

        if ($this->mode() === RequestMode::STREAMED) {
            return StreamParser::fromRequest($this->request, [
                'body_size_limit' => $this->bodySizeLimit(),
                'field_count_limit' => $this->fieldCountLimit(),
            ]);
        }

        return FormParser::fromRequest($this->request, [
            'body_size_limit' => $this->bodySizeLimit(),
            'field_count_limit' => $this->fieldCountLimit(),
        ]);
    }
}
