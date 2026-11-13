<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SignIn\SignedInSession;
use Closure;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The portal's and the admin screens' door: a browser with nobody signed in is sent to start a
 * sign-in, which brings the person back to the page they asked for. Its alias is `signedIn`. Whether
 * the person may see an admin screen is the API's answer, asked by the screen (docs/design.md PRM-11).
 */
final readonly class RequireSignIn
{
    /** The middleware's alias in a route file. */
    public const string ALIAS = 'signedIn';

    /**
     * @param  SignedInSession  $session  Whether a person is signed in.
     * @param  UrlGenerator  $urls  The sign-in's address.
     */
    public function __construct(
        private SignedInSession $session,
        private UrlGenerator $urls,
    ) {}

    /**
     * Let a signed-in person through, and send anyone else to sign in.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->session->isSignedIn()) {
            return $next($request);
        }

        return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $request->getRequestUri()]));
    }
}
