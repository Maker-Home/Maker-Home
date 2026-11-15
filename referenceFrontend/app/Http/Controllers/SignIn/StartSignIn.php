<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Http\Controllers\SignIn\Links\AskForLink;
use App\Services\SignIn\SignedInSession;
use App\Services\SignIn\SignInFlow;
use App\Support\Admin\FormFaults;
use App\Support\LocalPath;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /signIn`: the sign-in form, drawn by the frontend itself (docs/design.md API-13, D199): an address
 * and a password, or an address to send a sign-in link to, and the way to a reset. `returnTo`, a path on
 * the frontend, is kept as the page to go to once signed in. A person already signed in here goes there
 * at once. The form asks for no shape of an address, since on a developer's machine the sample admin
 * signs in with a short name. A request for a link that was refused comes back here: its refusal, in the
 * server's words, is drawn in the link's region with the address typed put back there
 * ({@see AskForLink::SIGN_IN_FORM}).
 */
final readonly class StartSignIn
{
    /**
     * @param  SignInFlow  $signIn  Where the page to go back to is kept.
     * @param  SignedInSession  $session  Whether a person is signed in here already.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
        private SignedInSession $session,
        private Factory $views,
    ) {}

    /**
     * Draw the form, or go on for a person signed in.
     *
     * @param  Request  $request  The request, with the page to go back to in `returnTo`.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $returnTo = $request->query('returnTo');
        if ($this->session->isSignedIn()) {
            return new RedirectResponse(LocalPath::orHome(is_string($returnTo) ? $returnTo : SignInFlow::HOME));
        }
        if (is_string($returnTo)) {
            $this->signIn->keepReturnTo($returnTo);
        }

        $linkAddress = $request->old('address');

        return new Response($this->views->make('signIn.form', [
            'address' => '',
            'refusal' => null,
            'linkRefusal' => FormFaults::fromSession($request->session())->refusalFor(AskForLink::SIGN_IN_FORM),
            'linkAddress' => is_string($linkAddress) ? $linkAddress : '',
        ])->render());
    }
}
