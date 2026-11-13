<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Api\CallerAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request on the connector's own listener came to the front over HTTPS, which the front ends, though
 * it reaches PHP over a socket with no TLS (docs/design.md SEC-53, SEC-54). The web server names that
 * listener in `MH_LISTENER`, which no caller can set, so the request is marked secure here, before
 * anything reads it: every address the frontend makes (the registered return address, each link, each
 * form's action) is then the https one the browser holds. On any other listener the request says
 * itself whether it is secure, and no header a caller sends is believed about it.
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
        if ($request->server->get('MH_LISTENER') === CallerAddress::CONNECTOR_LISTENER) {
            $request->server->set('HTTPS', 'on');
        }

        return $next($request);
    }
}
