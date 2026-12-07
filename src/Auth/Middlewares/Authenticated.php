<?php

declare(strict_types=1);

namespace Phenix\Auth\Middlewares;

use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Phenix\App;
use Phenix\Auth\AuthenticationManager;
use Phenix\Auth\Events\FailedTokenValidation;
use Phenix\Auth\Events\TokenValidated;
use Phenix\Auth\Middlewares\Concerns\InteractsWithBearerTokens;
use Phenix\Auth\User;
use Phenix\Facades\Config;
use Phenix\Facades\Event;
use Phenix\Http\Constants\HttpStatus;
use Phenix\Http\Ip;
use Phenix\Http\Request as HttpRequest;

class Authenticated implements Middleware
{
    use InteractsWithBearerTokens;

    public function handleRequest(Request $request, RequestHandler $next): Response
    {
        $authorizationHeader = $request->getHeader('Authorization');

        if (! $this->hasBearerScheme($authorizationHeader)) {
            return $this->unauthorized();
        }

        $token = $this->extractBearerToken($authorizationHeader);

        /** @var AuthenticationManager $auth */
        $auth = App::make(AuthenticationManager::class);

        $clientIp = Ip::make($request)->hash();

        if ($token === null || ! $auth->validate($token)) {
            Event::emitAsync(new FailedTokenValidation(
                request: new HttpRequest($request),
                clientIp: $clientIp,
                reason: $token === null ? 'invalid_format' : 'validation_failed',
                attemptedToken: $token,
                attemptCount: $auth->getAttempts($clientIp)
            ));

            $auth->increaseAttempts($clientIp);

            return $this->unauthorized();
        }

        Event::emitAsync(new TokenValidated(
            token: $auth->user()?->currentAccessToken(),
            request: new HttpRequest($request),
            clientIp: $clientIp
        ));

        $auth->resetAttempts($clientIp);

        $request->setAttribute(Config::get('auth.users.model', User::class), $auth->user());

        return $next->handleRequest($request);
    }

    protected function unauthorized(): Response
    {
        return response()->json([
            'message' => 'Unauthorized',
        ], HttpStatus::UNAUTHORIZED)->send();
    }
}
