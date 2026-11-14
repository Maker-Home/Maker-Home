<?php

declare(strict_types=1);

namespace App\Http\Controllers\FreshProof;

use App\Http\Controllers\SignIn\OpenSecurityPage;
use App\Services\Admin\FreshProofs;
use App\Services\SignIn\SignInFlow;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /freshProof/return`: the frontend's one return address from the server's sign-in pages, which it
 * registers as a client, exactly (docs/design.md SEC-59, SEC-21, API-14). The server sends the browser
 * back here with the state a fresh proof or the second factor was asked with. The form that waited under
 * that state is offered once, to the person who sent it, to send again; the person presses to finish,
 * so nothing is sent for them unseen, and the form carries only the state ({@see FreshProofs::offer()}).
 * A page that only reads is opened again at once, with its query. The browser's session id is replaced
 * here, as at each fresh proof (SEC-19), and the entry under the old id is destroyed with what it held.
 * A state nothing waits under, an old one or one from another browser, is answered as not found.
 *
 * The server's security page sends the browser back here too, with no state: it goes on to the page the
 * person left for it ({@see OpenSecurityPage}).
 *
 * The server sends the browser back with `error=signInNeeded` and nothing proven when the browser was
 * not signed in, at the server's sign-in pages, to the sign-in session that asked (R91, R127). The
 * frontend's sign-in is then ended and the person signed in again. The form that waited is kept across
 * that, for the same person only, and once they are back it asks anew for what it waited for
 * ({@see ResumeAfterSignIn}).
 */
final readonly class FinishFreshProof
{
    /** The error the server's sign-in pages send back when the browser must sign in again. */
    public const string SIGN_IN_NEEDED = 'signInNeeded';

    /**
     * @param  FreshProofs  $proofs  The forms that wait.
     * @param  Session  $session  The browser's session, whose id is replaced.
     * @param  Factory  $views  Blade.
     * @param  SignInFlow  $signIn  Ends the sign-in, when the server asks for a new one.
     * @param  UrlGenerator  $urls  The address that starts a sign-in.
     */
    public function __construct(
        private FreshProofs $proofs,
        private Session $session,
        private Factory $views,
        private SignInFlow $signIn,
        private UrlGenerator $urls,
    ) {}

    /**
     * Offer the waiting form.
     *
     * @param  Request  $request  The request, with the state in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $state = $request->query('state');
        if ($state === null && $request->query('error') === null) {
            $back = $this->session->pull(OpenSecurityPage::RETURN_KEY);

            return is_string($back) ? new RedirectResponse($back, 303) : $this->nothing();
        }
        if (! is_string($state) || $state === '') {
            return $this->nothing();
        }
        if ($request->query('error') === self::SIGN_IN_NEEDED) {
            $dropped = $this->proofs->take($state);
            if ($dropped === null) {
                return $this->nothing();
            }
            $this->signIn->signOut();
            $this->proofs->keepAcrossSignIn($dropped);

            return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $this->urls->route('freshProof.again', [], false)]), 303);
        }
        $pending = $this->proofs->offer($state);
        if ($pending === null) {
            return $this->nothing();
        }
        $this->session->regenerate(true);
        if ($pending->method === 'GET') {
            return new RedirectResponse($pending->pageAddress(), 303);
        }

        return new Response($this->views->make('freshProof.finish', ['pending' => $pending, 'state' => $state])->render());
    }

    /**
     * The page that says nothing waits.
     */
    private function nothing(): Response
    {
        return new Response($this->views->make('freshProof.nothing')->render(), 404);
    }
}
