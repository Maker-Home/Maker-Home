<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SecretFields;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The content security policy on every answer the frontend gives, error pages included (docs/design.md
 * SEC-18, SEC-19).
 *
 * Everything comes from the frontend's own origin: no inline script, no `style` attribute and no
 * `<style>` element, no other host. The kit's stylesheet draws some small pictures as `data:` images,
 * so images may be those too. A form posts only to the frontend itself; the browser is sent to the
 * server's sign-in pages by a redirect from a link, which the policy does not govern. No page may be
 * framed. A checkout page will add its payment plugin's script to its own answer when it comes.
 * A page's address is sent as the referrer only to the frontend itself, and the address of a link's
 * landing, whose query carries the link's secret once, is sent to nobody ({@see SecretFields::inAddress()}).
 */
final readonly class ContentSecurityHeaders
{
    /** The header. */
    public const string HEADER = 'Content-Security-Policy';

    /** The policy. */
    public const string POLICY = "default-src 'self'; img-src 'self' data:; script-src 'self'; style-src 'self'; "
        ."connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    /**
     * Set the policy on the answer.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set(self::HEADER, self::POLICY);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', SecretFields::inAddress($request) ? 'no-referrer' : 'same-origin');

        return $response;
    }
}
