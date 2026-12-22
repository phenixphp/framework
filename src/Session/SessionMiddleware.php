<?php

declare(strict_types=1);

namespace Phenix\Session;

use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Session\Session;
use Amp\Http\Server\Session\SessionMiddleware as AmpSessionMiddleware;
use Throwable;

/** @internal */
class SessionMiddleware implements Middleware
{
    public function __construct(
        private AmpSessionMiddleware $middleware,
        private Cookie $cookie,
        private string $cookieName,
    ) {
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        try {
            $response = $this->middleware->handleRequest($request, $requestHandler);
        } catch (Throwable $error) {
            if ($request->hasAttribute(Session::class)) {
                $session = $request->getAttribute(Session::class);

                if ($session instanceof Session) {
                    $session->unlockAll();
                }

                $request->removeAttribute(Session::class);
            }

            throw $error;
        }

        $cookie = $response->getCookie($this->cookieName);

        if ($cookie !== null && $cookie->getValue() !== '' && $request->hasAttribute(Session::class)) {
            $session = $request->getAttribute(Session::class);

            if (! $session instanceof Session || $session->getId() !== $cookie->getValue()) {
                return $response;
            }

            $response->setCookie($cookie->withAttributes(
                $cookie->getAttributes()->withExpiry($this->cookie->expiry()),
            ));
        }

        return $response;
    }
}
