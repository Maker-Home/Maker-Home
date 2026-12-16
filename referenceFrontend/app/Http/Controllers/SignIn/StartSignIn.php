<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Services\SignIn\SignedInSession;
use App\Services\SignIn\SignInFlow;
use App\Services\SignIn\SignInFormPage;
use App\Support\LocalPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /sign-in`: the sign-in page, drawn by the frontend itself (docs/design.md API-13, SEC-70, D199): Sign
 * in with a passkey, then an address and a password, and the ways to a reset and to the page that sends a
 * sign-in link ({@see SignInFormPage}). `returnTo`, a path on the frontend, is kept as the page to go to
 * once signed in. A person already signed in here goes there at once. The form asks for no shape of an
 * address, since on a developer's machine the sample admin signs in with a short name.
 */
final readonly class StartSignIn
{
    /**
     * @param  SignInFlow  $signIn  Where the page to go back to is kept.
     * @param  SignedInSession  $session  Whether a person is signed in here already.
     * @param  SignInFormPage  $page  The page.
     */
    public function __construct(
        private SignInFlow $signIn,
        private SignedInSession $session,
        private SignInFormPage $page,
    ) {}

    /**
     * Draw the form, or go on for a person signed in.
     *
     * @param  Request  $request  The request, with the page to go back to in `returnTo`.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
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

        return $this->page->draw($request);
    }
}
