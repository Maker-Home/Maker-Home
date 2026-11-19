<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SignInPages\SignIns;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * Signing out on the sign-in pages (docs/design.md SEC-21, API-13): the page offers a press, and the
 * press ends the browser's sign-in session, every token issued under it with it, and starts the
 * browser's session afresh. The page then says the browser is signed out. The person's other sessions
 * and their personal tokens go on.
 */
final readonly class SignOutPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page: a press while signed in, and the word that the browser is signed out otherwise.
     */
    public function show(): Response
    {
        $session = $this->signIns->current();

        return $this->page('signIn.signOut', ['name' => $session?->signedInPerson()->display_name]);
    }

    /**
     * Sign out.
     *
     * @param  PressRequest  $form  The press.
     */
    public function signOut(PressRequest $form): RedirectResponse
    {
        $this->signIns->signOut($form);

        return $this->onTo(SignInPagesAddresses::SIGN_OUT);
    }
}
