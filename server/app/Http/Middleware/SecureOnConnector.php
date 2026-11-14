<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SettingsReader;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\RateLimits\RateLimitSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request on the connector's own listener reaches PHP over a socket with no TLS, whatever scheme the
 * browser used to reach the front (docs/design.md SEC-18, SEC-53, SEC-54, SEC-55). The web server names
 * that listener in `MH_LISTENER`, which no caller can set, and the front states the browser's scheme in a
 * header whose name is a setting (`frontSchemeHeader`). So, first of all the steps, before anything reads
 * the request: one the front states came over HTTPS is marked secure, and every address the server makes
 * from it (a sign-in page's redirect, the return to the authorization address) is the https one the
 * browser holds; any other is answered at once with a redirect to the same address over https, which
 * keeps its method, and nothing of it is served, so no page where a password is typed is loaded over
 * plain HTTP and no form posted over it is taken. Nothing here relies on the front to redirect, though
 * the written install has it do so too. On any other listener the request says itself whether it is
 * secure, and no header a caller sends is believed about it.
 */
final readonly class SecureOnConnector
{
    /** The scheme the front states for a request that came to it over HTTPS. */
    private const string SECURE_SCHEME = 'https';

    /**
     * @param  SettingsReader  $settings  The front's scheme header.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * Mark a request on the connector's listener that came over HTTPS as secure, and send any other one
     * to the https address.
     *
     * @param  Request  $request  The request, as it arrived.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->server->get('MH_LISTENER') !== TrustedCallerAddress::CONNECTOR_LISTENER) {
            return $next($request);
        }
        $stated = $request->headers->get($this->settings->text(RateLimitSettings::FRONT_SCHEME_HEADER));
        if (strtolower(trim((string) $stated)) !== self::SECURE_SCHEME) {
            return new RedirectResponse(self::SECURE_SCHEME.'://'.$request->getHost().$request->getRequestUri(), Response::HTTP_PERMANENTLY_REDIRECT);
        }
        $request->server->set('HTTPS', 'on');

        return $next($request);
    }
}
