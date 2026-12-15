<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use App\Services\SignInPages\ClientOrigins;
use App\Services\SignInPages\SignInPageChallenges;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The headers every answer of the sign-in pages carries, error pages included (docs/design.md SEC-18,
 * SEC-32, SEC-62).
 *
 * The content security policy allows no image and no stylesheet but the server's own, and no script but
 * the server's own files: the pages are plain server pages, drawn by the server's own copy of the kit's
 * stylesheet and its own (D190), with no inline style, and the one script is the file that talks to the
 * browser's passkeys (`public/assets/signIn/passkey.js`) and the one that writes the challenge's answer
 * (`public/assets/signIn/challenge.js`), never a script in a page. A page that draws the challenge of a
 * step of signing in allows the challenge service's host for scripts and frames, on its own answer alone
 * ({@see SignInPageChallenges}). A form posts only to the server itself, and to the
 * origins of the registered clients' return addresses, because a browser holds a form's post to the
 * policy through the redirects that follow it, and a sign-in or a reauthentication ends by sending the
 * browser back to its client. No page may be framed. A page opened from a link sends no referrer, so a
 * link's secret never leaves in one, and nothing is stored along the way (the API layer's `no-store`
 * is on every answer already). A browser is told to reach the server only over HTTPS for a year.
 */
final readonly class PageHeaders
{
    /** The header. */
    public const string POLICY_HEADER = 'Content-Security-Policy';

    /** The policy, but for where a form may post. */
    public const string POLICY = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'";

    /** HTTPS only, for a year, on this host. */
    public const string TRANSPORT_SECURITY = 'max-age=31536000';

    /**
     * @param  ClientOrigins  $clients  The origins a form may end at.
     */
    public function __construct(private ClientOrigins $clients) {}

    /**
     * Set the headers on the answer.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the pages' layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set(self::POLICY_HEADER, SignInPageChallenges::policyFor($request, self::POLICY)."; form-action 'self'".implode('', array_map(static fn (string $origin): string => ' '.$origin, $this->clients->all())));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Strict-Transport-Security', self::TRANSPORT_SECURITY);

        return $response;
    }
}
