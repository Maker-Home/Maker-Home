<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Enums\SignInPages\PasswordCheck;
use App\Http\Requests\SignInPages\AddressRequest;
use App\Http\Requests\SignInPages\PasswordSignInRequest;
use App\Jobs\SignInPages\SendSignInLink;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Services\SignInPages\PasswordProofs;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignIns;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInPagesAddresses;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The sign-in page (docs/design.md API-13, API-14, SEC-16, SEC-20): a password, or an emailed link.
 *
 * Both forms are offered to every address alike. A password is checked with the same work whether or
 * not the address is on file, and a refusal never says which part was wrong. A right password shorter
 * than the account now asks signs nobody in: the page says so and offers the link that sets a new one. Asking for a link answers
 * at once, the same for every address, and leaves whether to send one to a job, so the page does the
 * same work either way; the link signs in the browser that opens it. Once signed in, the browser goes
 * back to the authorization address that sent it here, which returns the code to the client.
 */
final readonly class SignInPage extends SignInPageController
{
    /** What a wrong address or password is told: never which. */
    public const string WRONG = 'That address and password do not go together. Check both, or ask for a sign-in link.';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInAccounts  $accounts  Who an address names.
     * @param  PasswordProofs  $passwords  Checks the password, counting and slowing guesses at one address.
     * @param  SignIns  $signIns  Signs the browser in.
     * @param  Dispatcher  $jobs  Pushes the job that sends a link.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     * @param  SampleAdmin  $sampleAdmin  The short name a developer's machine takes for its sample admin.
     * @param  DevelopmentSignIns  $development  Whether it is the sample admin's sign-in there.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInAccounts $accounts,
        private PasswordProofs $passwords,
        private SignIns $signIns,
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
        private SampleAdmin $sampleAdmin,
        private DevelopmentSignIns $development,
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
        $address = $this->sampleAdmin->addressFor($form->address());
        $person = $this->accounts->byAddress($address);
        $checked = $this->passwords->check($form, $person, $address, $form->password());
        if ($checked === PasswordCheck::Held) {
            return $this->backTo(SignInPagesAddresses::SIGN_IN, ['password' => $this->passwords->heldWords($form, $address)], ['address' => $address]);
        }
        if ($person === null || $checked === PasswordCheck::Wrong) {
            return $this->backTo(SignInPagesAddresses::SIGN_IN, ['password' => self::WRONG], ['address' => $address]);
        }
        if ($checked === PasswordCheck::TooShort) {
            return $this->tooShort(SignInPagesAddresses::SIGN_IN, 'password', ['address' => $address]);
        }

        if ($this->development->appliesTo($person, $form->password())) {
            return $this->onTo($this->signIns->afterDevelopmentSignIn($form, $person));
        }

        return $this->onTo($this->signIns->afterFirstFactor($form, $person, SignInFactor::Password));
    }

    /**
     * Ask for a sign-in link.
     *
     * @param  AddressRequest  $form  The address.
     */
    public function link(AddressRequest $form): RedirectResponse
    {
        $this->jobs->dispatch((new SendSignInLink($form->address(), LinkKind::SignIn))->onQueue($this->queue->name));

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
