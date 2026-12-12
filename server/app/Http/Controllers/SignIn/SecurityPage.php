<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignInPages\PasswordCheck;
use App\Enums\SignInPages\SecurityChange;
use App\Http\Requests\SignInPages\ChangePasswordRequest;
use App\Http\Requests\SignInPages\ChangeSignInAddressRequest;
use App\Http\Requests\SignInPages\SecurityLinkRequest;
use App\Http\Requests\SignInPages\SecurityRequest;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\PasswordChanges;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SecurityReauthentications;
use App\Services\SignInPages\SignInAddressRequests;
use App\Services\SignInPages\SignInAddressUndos;
use App\Services\SignInPages\SignIns;
use App\Support\FirstParty\FrontendOrigin;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The security page, `/signIn/security` (docs/design.md API-13, R37, SEC-20, SEC-21, MEM-21): where a
 * signed-in person changes their own password and their own sign-in address, and nowhere else. A browser
 * that is not signed in is sent to sign in first, and comes back.
 *
 * Each change asks for a reauthentication, each time: the password in use, sent with the form, or, for a
 * person who has no second factor, whether or not they have a password, an emailed link pressed in this
 * browser for that one change (SEC-59, R91). A person who has a second factor is also sent to the step
 * after the first factor, and nothing changes until they have given it there for the change. A right
 * password shorter than the account now asks proves nothing: the page says so and offers the reset
 * link. The person's second factors are set up and removed on a page of their
 * own, which this page links to. A new password
 * ends every other browser's sign-in session of the person and keeps this one. A new sign-in address is
 * asked to confirm first, by a link sent to it, and replaces the old only once it is opened there,
 * naming this session, which is kept when the others end.
 *
 * A client that sent the person here names itself and the address to come back to; when it registered
 * that address exactly, the page offers the way back. The way back is kept in the browser's session
 * while the person is on the page, and the link that confirms a new sign-in address lands on its origin
 * where that is a first-party frontend's (API-13).
 */
final readonly class SecurityPage extends SignInPageController
{
    /** Where the way back is kept in the browser's session. */
    private const string RETURN_KEY = 'signInPages.securityReturn';

    /** What a wrong password in use is told. */
    private const string WRONG = 'That is not your password.';

    /** What a change sent with no password and no link pressed is told. */
    private const string NO_REAUTHENTICATION = 'Type your password, or get a link by email to confirm it is you.';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in.
     * @param  Passwords  $passwords  Judges new passwords.
     * @param  SecurityReauthentications  $reauthentications  Whether the browser has proven for a change.
     * @param  PasswordChanges  $changes  Sets a new password.
     * @param  SignInAddressRepository  $signInAddresses  The person's sign-in address.
     * @param  SignInAddressRequests  $addressRequests  Asks a new address to confirm.
     * @param  SecondFactorStep  $secondFactor  The step for a person who has a second factor.
     * @param  ClientService  $clients  The client that sent the person here.
     * @param  LinkMessages  $messages  Sends a security reauthentication's link.
     * @param  SecondFactorStates  $secondFactors  Whether the person has a second factor.
     * @param  SignInAddressUndos  $undos  Whether an undo of the person's own last change can still be pressed.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private Passwords $passwords,
        private SecurityReauthentications $reauthentications,
        private PasswordChanges $changes,
        private SignInAddressRepository $signInAddresses,
        private SignInAddressRequests $addressRequests,
        private SecondFactorStep $secondFactor,
        private ClientService $clients,
        private LinkMessages $messages,
        private SecondFactorStates $secondFactors,
        private SignInAddressUndos $undos,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page.
     *
     * @param  SecurityRequest  $form  The client and the address to come back to, if a client sent the person.
     */
    public function show(SecurityRequest $form): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $client = $form->client();
        $returnAddress = $form->returnAddress();
        if ($client !== null || $returnAddress !== null) {
            $found = $client === null ? null : $this->clients->find($client);
            $back = $found !== null && $found->isRegistered() && in_array($returnAddress, $found->redirect_uris, true)
                ? ['client' => $found->name, 'address' => (string) $returnAddress]
                : null;
            $form->session()->put(self::RETURN_KEY, $back);
        }
        $person = $session->signedInPerson();

        return $this->page('signIn.security', [
            'name' => $person->display_name,
            'signInAddress' => $this->signInAddresses->findForPerson($person)?->value,
            'minPasswordLength' => $this->passwords->minPasswordLength($person),
            'suggestedPasswordLength' => $this->passwords->suggestedPasswordLength($person),
            'back' => $this->backOf($form->session()),
            'secondFactorPage' => SecondFactorPagesAddresses::FACTORS,
            'offersLink' => ! $this->secondFactors->isSetUp($person),
            'passwordProven' => $this->reauthentications->linkWaits($form, $session, SecurityChange::Password),
            'addressProven' => $this->reauthentications->linkWaits($form, $session, SecurityChange::SignInAddress),
        ]);
    }

    /**
     * Change the password. The new password is judged before the reauthentication is taken, so a link's mark is
     * spent only on a change that is made.
     *
     * @param  ChangePasswordRequest  $form  The password in use and the new one, twice.
     */
    public function password(ChangePasswordRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $person = $session->signedInPerson();
        $password = $form->password();
        $refusal = $this->passwords->refusalOf($person, $password);
        if ($refusal !== null) {
            return $this->backTo(SignInPagesAddresses::SECURITY, ['password' => $refusal]);
        }
        $refused = $this->reauthenticationRefusal($form, $session, SecurityChange::Password, $form->currentPassword(), 'currentPassword')
            ?? $this->secondFactorRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $this->changes->change($person, $password, $session, $form);
        $form->session()->flash('status', 'Your password is changed. Every other device you were signed in on is signed out.');

        return $this->onTo(SignInPagesAddresses::SECURITY);
    }

    /**
     * Ask a new sign-in address to confirm the change.
     *
     * @param  ChangeSignInAddressRequest  $form  The password in use and the new address.
     */
    public function signInAddress(ChangeSignInAddressRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $person = $session->signedInPerson();
        $pending = $this->undos->ownChangeRefusal($person);
        if ($pending !== null) {
            return $this->backTo(SignInPagesAddresses::SECURITY, ['address' => $pending->message]);
        }
        $refused = $this->reauthenticationRefusal($form, $session, SecurityChange::SignInAddress, $form->currentPassword(), 'addressPassword')
            ?? $this->secondFactorRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $back = $this->backOf($form->session());
        $asked = $this->addressRequests->askOwn($person, $form->address(), $session, statedOrigin: $back === null ? null : FrontendOrigin::ofAddress($back['address'])?->text());
        if ($asked !== true) {
            return $this->backTo(SignInPagesAddresses::SECURITY, ['address' => $asked instanceof Refusal ? $asked->message : $asked->refusal->message]);
        }
        $form->session()->flash('status', 'A link has been sent to the new address. Your sign-in address changes once it is opened there.');

        return $this->onTo(SignInPagesAddresses::SECURITY);
    }

    /**
     * Email a link that allows one change, to a person who has no second factor.
     *
     * @param  SecurityLinkRequest  $form  The change the link is for.
     */
    public function link(SecurityLinkRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $change = $form->change();
        $back = $change === SecurityChange::SecondFactor ? SecondFactorPagesAddresses::FACTORS : SignInPagesAddresses::SECURITY;
        if ($this->secondFactors->isSetUp($session->signedInPerson())) {
            return $this->backTo($back, ['change' => 'You confirm it is you with your second factor.']);
        }
        $this->messages->sendSecurityReauthentication($session->signedInPerson(), $session, $change);
        $form->session()->flash('status', 'A link has been sent to your sign-in address. Open it in this browser to continue.');

        return $this->onTo($back);
    }

    /**
     * Whether a change may go on as far as its first reauthentication: the browser has proven for it, by the password
     * in use or an emailed link. It is asked before {@see secondFactorRefusal()}, and so is anything else
     * that can refuse the change, so a mistyped password or a new one refused does not use up the second
     * factor given for the change.
     *
     * @param  Request  $request  The form's request.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  SecurityChange  $change  The change.
     * @param  string  $password  The password in use, as typed; empty when the form sent none.
     * @param  string  $field  The form's field for it.
     * @return ?RedirectResponse Where to send the browser instead; null to go on.
     */
    private function reauthenticationRefusal(Request $request, SignInSession $session, SecurityChange $change, #[\SensitiveParameter] string $password, string $field): ?RedirectResponse
    {
        $checked = $this->reauthentications->check($request, $session, $change, $password);
        if ($checked === PasswordCheck::TooShort) {
            return $this->tooShort(SignInPagesAddresses::SECURITY, $field);
        }
        if ($checked === PasswordCheck::Held) {
            return $this->backTo(SignInPagesAddresses::SECURITY, [$field => $this->reauthentications->heldWords($request, $session)]);
        }
        if ($checked === PasswordCheck::Wrong) {
            return $this->backTo(SignInPagesAddresses::SECURITY, [$field => $password === '' ? self::NO_REAUTHENTICATION : self::WRONG]);
        }

        return null;
    }

    /**
     * Whether a change may go on as far as the second factor: the person has none, or has just given it
     * for this change, which this uses up; otherwise the step, which names the change.
     *
     * @param  Request  $request  The form's request, whose address names the change.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @return ?RedirectResponse Where to send the browser instead; null to go on.
     */
    private function secondFactorRefusal(Request $request, SignInSession $session): ?RedirectResponse
    {
        $step = $this->secondFactor->getChangeStep($session, '/'.$request->path());

        return $step === null ? null : $this->onTo($step);
    }

    /**
     * The way back to the client kept for the browser, or null.
     *
     * @param  Session  $session  The browser's session.
     * @return ?array{client: string, address: string}
     */
    private function backOf(Session $session): ?array
    {
        $back = $session->get(self::RETURN_KEY);

        return is_array($back) && is_string($back['client'] ?? null) && is_string($back['address'] ?? null)
            ? ['client' => $back['client'], 'address' => $back['address']]
            : null;
    }
}
