<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Portal\DeviceId;
use Closure;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads this browser's device id from its cookie before a request of the portal, and writes it back after,
 * a new one where the browser held none or one of another shape (docs/design.md ACC-26).
 *
 * The cookie is `__Host-mhDevice` ({@see DeviceId}): HttpOnly, Secure, SameSite=Lax, for the exact host
 * with no Domain and the path `/`, kept a year from each answer, so a browser that opens the portal now
 * and then never loses it. It is written on the portal's pages that open a session, behind the sign-in
 * door or sent to it; the badge page and the files a service worker keeps open no session and set no
 * cookie, so a page the worker keeps carries nothing of the browser. A browser whose first page of the
 * portal is the badge page therefore enrolls once with no device id, by design: that enrollment is not
 * replaced later, and every later one names the device. Every other page leaves it alone.
 */
final readonly class KeepDeviceId
{
    /**
     * @param  DeviceId  $deviceId  The request's device id.
     * @param  ClockInterface  $clock  The time, for when the cookie runs out.
     */
    public function __construct(
        private DeviceId $deviceId,
        private ClockInterface $clock,
    ) {}

    /**
     * Note the id the browser holds, pass the request on, and write the id to the cookie.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('portal', 'portal/*') || ! $request->hasSession()) {
            return $next($request);
        }
        $held = $request->cookies->get(DeviceId::COOKIE);
        $this->deviceId->arrived(is_string($held) ? $held : null);

        $response = $next($request);

        $expires = $this->clock->now()->getTimestamp() + DeviceId::COOKIE_SECONDS;
        $response->headers->setCookie(Cookie::create(DeviceId::COOKIE, $this->deviceId->toWrite(), $expires, '/', null, true, true, false, Cookie::SAMESITE_LAX));

        return $response;
    }
}
