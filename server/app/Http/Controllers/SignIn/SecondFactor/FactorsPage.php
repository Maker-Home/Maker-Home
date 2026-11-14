<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignInPages\PasswordCheck;
use App\Enums\SignInPages\SecurityChange;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\SecondFactor\ChangeFactorRequest;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\SecurityProofs;
use App\Services\SignInPages\SignIns;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\WaitingSetUp;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

/**
 * A person's second factors, on the security pages (docs/design.md SEC-2, SEC-21, SEC-59, NTF-9, API-13,
 * OPS-31): where a signed-in person sets up an authenticator app or a passkey or security key, removes
 * one, and makes new recovery codes. A browser that is not signed in is sent to sign in first.
 *
 * Each change asks for a fresh proof, each time: a person who has no second factor types the password in
 * use with the change, or presses an emailed link for it in this browser ({@see SecurityProofs}); one who has a second factor gives it on the step's page first, and then makes the
 * change. Setting a factor up goes on, in the same browser, to the page that sets it up, with no second
 * proof. Each change is told to the person through the security notices, by the hook the second factor
 * part announces. A person who holds a role and has no second factor is told that their role's powers
 * start once one is set up; removing the last one leaves those powers off until another is.
 */
final readonly class FactorsPage extends SignInPageController
{
    /** What a wrong password in use is told. */
    private const string WRONG = 'That is not your password.';

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in.
     * @param  SecondFactorService  $factors  The person's second factors.
     * @param  SecondFactorStep  $step  The step before a change, for a person who has a second factor.
     * @param  SecurityProofs  $proofs  Whether the browser has proven for the change, by password or emailed link.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private SecondFactorService $factors,
        private SecondFactorStep $step,
        private SecurityProofs $proofs,
        private ClockInterface $clock,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $person = $session->person;
        $setUp = $this->factors->isSetUp($person);

        return $this->page('signIn.secondFactor.factors', [
            'authenticators' => $this->factors->authenticatorsOf($person),
            'passkeys' => $this->factors->passkeysOf($person),
            'unusedRecoveryCodes' => $setUp ? $this->factors->unusedRecoveryCodes($person) : 0,
            'setUp' => $setUp,
            'forRole' => $this->step->forSetUp($person) !== null,
            'linkProven' => $this->proofs->linkWaits($request, $session, SecurityChange::SecondFactor),
        ]);
    }

    /**
     * Begin setting up an authenticator app: its new secret waits in this browser for a first code.
     *
     * @param  ChangeFactorRequest  $form  The password in use, for a person with no second factor.
     */
    public function beginAuthenticator(ChangeFactorRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $refused = $this->proofRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        WaitingSetUp::authenticator($form->session(), $session, $this->factors->newAuthenticator($session->person), $this->factors->isSetUp($session->person), $this->now());
        AgainReturn::keepOn($form->session(), $session, $this->now());

        return $this->onTo(SecondFactorPagesAddresses::AUTHENTICATOR);
    }

    /**
     * Begin registering a passkey or security key.
     *
     * @param  ChangeFactorRequest  $form  The password in use, for a person with no second factor.
     */
    public function beginPasskey(ChangeFactorRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $refused = $this->proofRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        WaitingSetUp::passkey($form->session(), $session, $this->factors->isSetUp($session->person), $this->now());
        AgainReturn::keepOn($form->session(), $session, $this->now());

        return $this->onTo(SecondFactorPagesAddresses::PASSKEY);
    }

    /**
     * Make new recovery codes, in place of the person's set.
     *
     * @param  ChangeFactorRequest  $form  The press.
     */
    public function newRecoveryCodes(ChangeFactorRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        if (! $this->factors->isSetUp($session->person)) {
            return $this->backTo(SecondFactorPagesAddresses::FACTORS, ['recoveryCodes' => 'Recovery codes come with a second factor. Set one up first.']);
        }
        $refused = $this->proofRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        KeptInBrowser::keepRecoveryCodes($form->session(), $session, $this->factors->newRecoveryCodes($session->person), $this->now());

        return $this->onTo(SecondFactorPagesAddresses::RECOVERY_CODES);
    }

    /**
     * The person's new recovery codes, shown this once. Where a client sent the person to give their
     * second factor again and they set one up instead, Done leads back to the client; where they were led
     * here to set up their first one on the way to a client or another sign-in page, Done leads on there
     * ({@see SignIns::returnAddress()}); where the way back to a client ran out meanwhile, Done leads to the
     * factors page, which says to go back to where they came from.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function recoveryCodes(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }

        $back = null;
        if ($this->factors->isSetUp($session->person)) {
            $ranOut = AgainReturn::ranOut($request->session(), $session, $this->now());
            $back = AgainReturn::take($request->session(), $session, $this->now());
            if ($back === null && $ranOut) {
                $request->session()->flash('status', AgainReturn::LAPSED);
            } elseif ($back === null && is_string($this->redirect->getIntendedUrl())) {
                $back = $this->signIns->returnAddress($request);
            }
        }

        return $this->page('signIn.secondFactor.recoveryCodes', [
            'codes' => KeptInBrowser::takeRecoveryCodes($request->session(), $session, $this->now()),
            'done' => $back ?? SecondFactorPagesAddresses::FACTORS,
        ]);
    }

    /**
     * Remove one of the person's authenticator apps.
     *
     * @param  ChangeFactorRequest  $form  The password in use, for a person with no second factor.
     * @param  string  $authenticatorId  The app's id, from the address.
     */
    public function removeAuthenticator(ChangeFactorRequest $form, string $authenticatorId): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $authenticator = $this->factors->findAuthenticator($session->person, $authenticatorId);
        if ($authenticator === null) {
            return new Response('', 404);
        }
        $refused = $this->proofRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $this->factors->removeAuthenticator($authenticator);

        return $this->removed($form, $session->person);
    }

    /**
     * Remove one of the person's passkeys or security keys.
     *
     * @param  ChangeFactorRequest  $form  The password in use, for a person with no second factor.
     * @param  string  $passkeyId  The passkey's id, from the address.
     */
    public function removePasskey(ChangeFactorRequest $form, string $passkeyId): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $passkey = $this->factors->findPasskey($session->person, $passkeyId);
        if ($passkey === null) {
            return new Response('', 404);
        }
        $refused = $this->proofRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $this->factors->removePasskey($passkey);

        return $this->removed($form, $session->person);
    }

    /**
     * Back to the page once a factor is removed, saying what follows.
     *
     * @param  ChangeFactorRequest  $form  The form.
     * @param  Person  $person  The person.
     */
    private function removed(ChangeFactorRequest $form, Person $person): RedirectResponse
    {
        $form->session()->flash('status', match (true) {
            $this->factors->isSetUp($person) => 'It is removed.',
            $this->step->forSetUp($person) !== null => 'It is removed. You have no second factor now, so your role\'s powers are off until you set one up.',
            default => 'It is removed. You have no second factor now, so you sign in with one factor.',
        });

        return $this->onTo(SecondFactorPagesAddresses::FACTORS);
    }

    /**
     * Whether a change may go on: the person gave their second factor for it on the step's page, or has
     * none and typed their password in use.
     *
     * @param  ChangeFactorRequest  $form  The form.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @return ?RedirectResponse Where to send the browser instead; null to go on.
     */
    private function proofRefusal(ChangeFactorRequest $form, SignInSession $session): ?RedirectResponse
    {
        $step = $this->step->forChange($session, '/'.$form->path());
        if ($step !== null) {
            return $this->onTo($step);
        }
        $person = $session->person;
        if ($this->factors->isSetUp($person)) {
            return null;
        }
        $checked = $this->proofs->check($form, $session, SecurityChange::SecondFactor, $form->currentPassword());
        if ($checked === PasswordCheck::TooShort) {
            return $this->tooShort(SecondFactorPagesAddresses::FACTORS, 'currentPassword');
        }
        if ($checked === PasswordCheck::Held) {
            return $this->backTo(SecondFactorPagesAddresses::FACTORS, ['currentPassword' => $this->proofs->heldWords($form, $session)]);
        }

        return $checked === PasswordCheck::Right ? null : $this->backTo(SecondFactorPagesAddresses::FACTORS, ['currentPassword' => self::WRONG]);
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
