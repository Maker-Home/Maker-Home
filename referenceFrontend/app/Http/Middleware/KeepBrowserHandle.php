<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Api\BrowserHandle;
use Closure;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the browser's handle from its cookie before the request, and writes the one an answer gave back
 * to the cookie after it (docs/design.md API-16, SEC-18, D199).
 *
 * The cookie is `__Host-mhBrowser`: HttpOnly, Secure, SameSite=Lax so that a link opened from an email
 * finds it, for the exact host with no Domain and the path `/`, kept a year, and encrypted with the
 * frontend's key by the web group's cookie step, which is outside this one. It is written only when an
 * answer gave a handle the browser does not hold, and taken away only when the handle was forgotten, so
 * every other answer sets no cookie of its own.
 */
final readonly class KeepBrowserHandle
{
    /**
     * @param  BrowserHandle  $handle  The request's handle.
     * @param  ClockInterface  $clock  The time, for when the cookie runs out.
     */
    public function __construct(
        private BrowserHandle $handle,
        private ClockInterface $clock,
    ) {}

    /**
     * Note the handle the browser holds, pass the request on, and write any new one to the cookie.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $held = $request->cookies->get(BrowserHandle::COOKIE);
        $this->handle->arrived(is_string($held) ? $held : null);

        $response = $next($request);

        $handle = $this->handle->toWrite();
        if ($handle !== null) {
            $response->headers->setCookie(self::cookie($handle, $this->clock->now()->getTimestamp() + BrowserHandle::COOKIE_SECONDS));
        } elseif ($this->handle->toForget()) {
            $response->headers->setCookie(self::cookie('', 1));
        }

        return $response;
    }

    /**
     * The handle's cookie.
     *
     * @param  string  $value  The handle, or nothing for a cookie that is taken away.
     * @param  int  $expires  When it runs out, in seconds since the Unix epoch.
     */
    private static function cookie(#[\SensitiveParameter] string $value, int $expires): Cookie
    {
        return Cookie::create(BrowserHandle::COOKIE, $value, $expires, '/', null, true, true, false, Cookie::SAMESITE_LAX);
    }
}
