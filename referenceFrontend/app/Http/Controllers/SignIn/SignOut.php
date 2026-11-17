<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Services\Portal\BadgeSignOut;
use App\Services\SignIn\SignInFlow;
use App\Support\LocalPath;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /signOut`: sign this browser out at the server and forget its session here, then go to the
 * public home page (docs/design.md SEC-21). The server is asked every time, whether or not anyone is
 * signed in here. It is a form, so the forgery check stands in front of it. Where the server could not
 * be told, the browser goes instead to the page that says so ({@see ShowSignOutNotFinished}); the
 * browser's handle is forgotten then, so it is not signed back in by itself. Each address it sends the
 * browser to is a path, so no Host the request named reaches it.
 *
 * A form that names a page to come back to in `returnTo`, a path on the frontend, goes on to the sign-in
 * form instead, which comes back to that page: the way on from a page the server refused because it no
 * longer knows the browser's sign-in (`signInNeeded`, the refusal component).
 *
 * A form that names this phone's badge enrollment has it revoked first ({@see BadgeSignOut}).
 */
final readonly class SignOut
{
    /**
     * @param  SignInFlow  $signIn  The sign-in.
     * @param  UrlGenerator  $urls  The home page's address.
     * @param  BadgeSignOut  $badge  Revokes this phone's badge.
     */
    public function __construct(
        private SignInFlow $signIn,
        private UrlGenerator $urls,
        private BadgeSignOut $badge,
    ) {}

    /** The form's field that names the page to sign in again for. */
    public const string RETURN_TO = 'returnTo';

    /**
     * Sign out.
     *
     * @param  Request  $request  The form, which may name a page to sign in again for and this phone's
     *                            badge enrollment.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $this->badge->revokeNamedIn($request);
        if (! $this->signIn->signOut()) {
            return new RedirectResponse($this->urls->route('signOut.notFinished', [], false), 303);
        }
        $returnTo = $request->request->get(self::RETURN_TO);
        if (is_string($returnTo) && LocalPath::is($returnTo)) {
            return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $returnTo], false), 303);
        }

        return new RedirectResponse($this->urls->route('public.home', [], false));
    }
}
