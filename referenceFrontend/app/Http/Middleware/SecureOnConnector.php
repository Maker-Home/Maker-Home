<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Api\CallerAddress;
use App\Support\FrontendWiring;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request on the connector's own listener reaches PHP over a socket with no TLS, whatever scheme the
 * browser used to reach the front (docs/design.md SEC-18, SEC-53, SEC-54, SEC-55). The web server names
 * that listener in `MH_LISTENER`, which no caller can set, and the front states the browser's scheme in
 * the header `MH_FRONT_SCHEME_HEADER` names. So, before anything reads the request: one the front states
 * came over HTTPS is marked secure, and every address the frontend makes (the registered return address,
 * each link, each form's action) is the https one the browser holds; any other is answered at once with a
 * redirect to the same address over https, which keeps its method, and nothing of it is served or taken.
 * Nothing here relies on the front to redirect, though the written install has it do so too. On any
 * other listener the request says itself whether it is secure, and no header a caller sends is believed
 * about it.
 */
final readonly class SecureOnConnector
{
    /** The scheme the front states for a request that came to it over HTTPS. */
    private const string SECURE_SCHEME = 'https';

    /**
     * @param  FrontendWiring  $wiring  The front's scheme header.
     */
    public function __construct(private FrontendWiring $wiring) {}

    /**
     * Mark a request on the connector's listener that came over HTTPS as secure, and send any other one
     * to the https address.
     *
     * @param  Request  $request  The request, as it arrived.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->server->get('MH_LISTENER') !== CallerAddress::CONNECTOR_LISTENER) {
            return $next($request);
        }
        $stated = $request->headers->get($this->wiring->frontSchemeHeader());
        if (strtolower(trim((string) $stated)) !== self::SECURE_SCHEME) {
            return new RedirectResponse(self::SECURE_SCHEME.'://'.$request->getHost().$request->getRequestUri(), Response::HTTP_PERMANENTLY_REDIRECT);
        }
        $request->server->set('HTTPS', 'on');

        return $next($request);
    }
}
