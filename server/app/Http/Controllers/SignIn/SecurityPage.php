<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\SecondFactorStep;
use App\Http\Requests\SignInPages\ChangePasswordRequest;
use App\Http\Requests\SignInPages\ChangeSignInAddressRequest;
use App\Http\Requests\SignInPages\SecurityRequest;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\PasswordChanges;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAddressRequests;
use App\Services\SignInPages\SignIns;
use App\Services\SignInPages\WrongPasswords;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The security page, `/signIn/security` (docs/design.md API-13, R37, SEC-20, SEC-21, MEM-21): where a
 * signed-in person changes their own password and their own sign-in address, and nowhere else. A browser
 * that is not signed in is sent to sign in first, and comes back.
 *
 * Each change asks for the password in use, which is the fresh proof it needs; a person who has a
 * second factor is also sent to the step after the first factor, and nothing changes until they have
 * given it there for the change. The person's second factors are set up and removed on a page of their
 * own, which this page links to. A new password
 * ends every other browser's sign-in session of the person and keeps this one. A new sign-in address is
 * asked to confirm first, by a link sent to it, and replaces the old only once it is opened there,
 * naming this session, which is kept when the others end.
 *
 * A client that sent the person here names itself and the address to come back to; when it registered
 * that address exactly, the page offers the way back. The way back is kept in the browser's session
 * while the person is on the page.
 */
final readonly class SecurityPage extends SignInPageController
{
    /** Where the way back is kept in the browser's session. */
    private const string RETURN_KEY = 'signInPages.securityReturn';

    /** What a wrong password in use is told. */
    private const string WRONG = 'That is not your password.';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  ConnectionInterface  $database  The transaction a request for a new address is kept in.
     * @param  SignIns  $signIns  The browser's sign-in.
     * @param  Passwords  $passwords  Checks and judges passwords.
     * @param  WrongPasswords  $wrongPasswords  Slows down guessing.
     * @param  PasswordChanges  $changes  Sets a new password.
     * @param  SignInAddresses  $signInAddresses  The person's sign-in address.
     * @param  SignInAddressRequests  $addressRequests  Asks a new address to confirm.
     * @param  SecondFactorStep  $secondFactor  The step for a person who has a second factor.
     * @param  ClientService  $clients  The client that sent the person here.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private ConnectionInterface $database,
        private SignIns $signIns,
        private Passwords $passwords,
        private WrongPasswords $wrongPasswords,
        private PasswordChanges $changes,
        private SignInAddresses $signInAddresses,
        private SignInAddressRequests $addressRequests,
        private SecondFactorStep $secondFactor,
        private ClientService $clients,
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
        $person = $session->person;

        return $this->page('signIn.security', [
            'name' => $person->name,
            'signInAddress' => $this->signInAddresses->of($person)?->value,
            'leastLength' => $this->passwords->leastLength($person),
            'suggestedLength' => $this->passwords->suggestedLength($person),
            'back' => $this->backOf($form->session()),
            'secondFactorPage' => SecondFactorPagesAddresses::FACTORS,
        ]);
    }

    /**
     * Change the password.
     *
     * @param  ChangePasswordRequest  $form  The password in use and the new one, twice.
     */
    public function password(ChangePasswordRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $person = $session->person;
        $refused = $this->proofRefusal($session, $person, $form->currentPassword(), 'currentPassword');
        if ($refused !== null) {
            return $refused;
        }
        $password = $form->password();
        $refusal = $this->passwords->refusalOf($person, $password);
        if ($refusal !== null) {
            return $this->backTo(SignInPagesAddresses::SECURITY, ['password' => $refusal]);
        }
        $this->changes->change($person, $password, $session);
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
        $person = $session->person;
        $refused = $this->proofRefusal($session, $person, $form->currentPassword(), 'addressPassword');
        if ($refused !== null) {
            return $refused;
        }
        $address = $form->address();
        $this->database->transaction(function () use ($person, $address, $session): void {
            $this->addressRequests->askOwn($person, $address, $session);
        });
        $form->session()->flash('status', 'A link has been sent to the new address. Your sign-in address changes once it is opened there.');

        return $this->onTo(SignInPagesAddresses::SECURITY);
    }

    /**
     * Whether a change may go on: the person typed their password in use, and has no second factor or
     * has just given it for this change. The password is checked first, so a mistyped one does not use up
     * the second factor given for the change.
     *
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  Person  $person  Its person.
     * @param  string  $password  The password in use, as typed.
     * @param  string  $field  The form's field for it.
     * @return ?RedirectResponse Where to send the browser instead; null to go on.
     */
    private function proofRefusal(SignInSession $session, Person $person, #[\SensitiveParameter] string $password, string $field): ?RedirectResponse
    {
        $counted = $this->signInAddresses->of($person)->value ?? $person->public_id;
        $this->wrongPasswords->slowDown($counted);
        if (! $this->passwords->matches($person, $password)) {
            $this->wrongPasswords->count($counted);

            return $this->backTo(SignInPagesAddresses::SECURITY, [$field => self::WRONG]);
        }
        $step = $this->secondFactor->forChange($session);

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
