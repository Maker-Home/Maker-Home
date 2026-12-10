<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\AddressRequest;
use App\Http\Requests\SignInPages\PasswordSignInRequest;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignIns;
use App\Support\Api\RefusalResponse;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The sign-in page (docs/design.md API-13, API-14, SEC-16, SEC-20): a password, or an emailed link.
 *
 * Both forms are offered to every address alike, and each runs its flow ({@see SignInFlows}), which a
 * first-party frontend's operations run too: a password is checked with the same work whether or not the
 * address is on file, and a refusal never says which part was wrong; a right password shorter than the
 * account now asks signs nobody in, and the page says so and offers the link that sets a new one. Asking
 * for a link answers at once, the same for every address; the link signs in the browser that opens it,
 * and lands on the first-party frontend that sent the browser here, where one did ({@see LinkLandings}).
 * Once signed in, the browser goes back to the authorization address that sent it here, which returns
 * the code to the client.
 */
final readonly class SignInPage extends SignInPageController
{
    /** What a wrong address or password is told: never which. */
    public const string WRONG = SignInFlows::WRONG;

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in, for a browser already signed in.
     * @param  SignInFlows  $flows  Signs in with a password, and asks for a link.
     * @param  LinkLandings  $landings  The frontend that sent the browser here.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private SignInFlows $flows,
        private LinkLandings $landings,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page; a browser already signed in goes on where it was sent from.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        if ($this->signIns->current() !== null) {
            return $this->onTo($this->signIns->returnAddress($request));
        }

        return $this->page('signIn.signIn');
    }

    /**
     * Sign in with a password.
     *
     * @param  PasswordSignInRequest  $form  The address and the password.
     */
    public function password(PasswordSignInRequest $form): RedirectResponse
    {
        $outcome = $this->flows->byPassword($form, $form->address(), $form->password());
        if ($outcome instanceof RefusalResponse) {
            $outcome = $outcome->refusal;
        }
        if (! $outcome instanceof SignInOutcome) {
            $kept = ['address' => $this->flows->addressOf($form->address())];

            return $outcome->code === RefusalCode::PasswordTooShort
                ? $this->tooShort(SignInPagesAddresses::SIGN_IN, 'password', $kept)
                : $this->backTo(SignInPagesAddresses::SIGN_IN, ['password' => $outcome->message], $kept);
        }

        return $this->onTo($outcome->next);
    }

    /**
     * Ask for a sign-in link.
     *
     * @param  AddressRequest  $form  The address.
     */
    public function link(AddressRequest $form): RedirectResponse
    {
        $this->flows->askLink($form, $form->address(), LinkType::SignIn, $this->landings->sentFrom($form));

        return $this->onTo(SignInPagesAddresses::LINK_SENT);
    }

    /**
     * What every request for a link is told.
     */
    public function linkSent(): Response
    {
        return $this->page('signIn.linkSent');
    }
}
