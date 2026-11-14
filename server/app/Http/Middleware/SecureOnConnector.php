<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\RateLimits\TrustedCallerAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request on the connector's own listener came to the front over HTTPS, which the front ends, though
 * it reaches PHP over a socket with no TLS (docs/design.md SEC-53, SEC-54). The web server names that
 * listener in `MH_LISTENER`, which no caller can set, so the request is marked secure here, first of all
 * the steps, before anything reads it: every address the server makes from the request (a sign-in
 * page's redirect, the return to the authorization address) is then the https one the browser holds,
 * and no page where a password is typed is loaded over plain HTTP. On any other listener the request
 * says itself whether it is secure, and no header a caller sends is believed about it.
 */
final readonly class SecureOnConnector
{
    /**
     * Mark a request on the connector's listener as secure.
     *
     * @param  Request  $request  The request, as it arrived.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->server->get('MH_LISTENER') === TrustedCallerAddress::CONNECTOR_LISTENER) {
            $request->server->set('HTTPS', 'on');
        }

        return $next($request);
    }
}
