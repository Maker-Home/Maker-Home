<?php

declare(strict_types=1);

namespace App\Http\Controllers\FreshProof;

use App\Services\Admin\FreshProofs;
use App\Services\SignIn\SignInFlow;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /freshProof/return`: where the server's proof page sends the browser back, with the state the
 * proof was asked with (docs/design.md SEC-59). The form that waited under that state is offered once,
 * to send again now that the proof is given; the person presses to finish, so nothing is sent for them
 * unseen, and the form carries only the state ({@see FreshProofs::offer()}). A page that only reads is
 * opened again at once, with its query. The browser's session id is replaced here, as at each fresh
 * proof (SEC-19). A state nothing waits under, an old one or one from another browser, is answered as
 * not found.
 *
 * The server sends the browser back with `error=signInNeeded` and no proof when the browser was not
 * signed in, at the server's sign-in pages, to the sign-in session that asked (R91). The frontend's
 * sign-in is then ended, the waiting form dropped, and the person signed in again, coming back to the
 * page they were on for a page that only reads, or to the portal, where the action asks for its proof
 * again once they make it.
 */
final readonly class FinishFreshProof
{
    /** The error the server's proof page sends back when the browser must sign in again. */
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
        if ($request->query('error') === self::SIGN_IN_NEEDED) {
            $dropped = is_string($state) && $state !== '' ? $this->proofs->take($state) : null;
            if ($dropped === null) {
                return new Response($this->views->make('freshProof.nothing')->render(), 404);
            }
            $this->signIn->signOut();
            $returnTo = $dropped->method === 'GET' ? ($dropped->input === [] ? $dropped->path : $dropped->path.'?'.http_build_query($dropped->input)) : '/';

            return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $returnTo]), 303);
        }
        $pending = is_string($state) && $state !== '' ? $this->proofs->offer($state) : null;
        if ($pending === null) {
            return new Response($this->views->make('freshProof.nothing')->render(), 404);
        }
        $this->session->regenerate();
        if ($pending->method === 'GET') {
            return new RedirectResponse($pending->input === [] ? $pending->path : $pending->path.'?'.http_build_query($pending->input), 303);
        }

        return new Response($this->views->make('freshProof.finish', ['pending' => $pending, 'state' => $state])->render());
    }
}
