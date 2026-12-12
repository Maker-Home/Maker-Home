<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignInPages\PasswordCheck;
use App\Enums\SignInPages\SecurityChange;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\SecondFactor\ChangeFactorRequest;
use App\Models\SignIn\SignInSession;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantReader;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactorPages\AuthenticatorSetUpFlows;
use App\Services\SecondFactorPages\PasskeySetUpFlows;
use App\Services\SignInPages\FrontendHome;
use App\Services\SignInPages\SecurityReauthentications;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\RemovedFactor;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SetUpReturn;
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
 * Each change asks for a reauthentication, each time: a person who has no second factor types the password in
 * use with the change, or presses an emailed link for it in this browser ({@see SecurityReauthentications}); one who has a second factor gives it on the step's page first, and then makes the
 * change. Setting a factor up goes on, in the same browser, to the page that sets it up, with no second
 * reauthentication. Each change is told to the person through the security notices, by the hook the second factor
 * part announces. A person who holds a role and has no second factor is told that their role's powers
 * start once one is set up; removing the last one leaves those powers off until another is.
 *
 * While a first-party frontend's marked key works, people sign in on that frontend's own pages, where a
 * passkey made here does not work: a passkey belongs to the address it was made at (R274). The page then
 * says so beside the passkey's button, and says to make one on the frontend's security pages after signing
 * in there. The button stays, since another client may still send people to these pages.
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
     * @param  SecurityReauthentications  $reauthentications  Whether the browser has proven for the change, by password or emailed link.
     * @param  ClockInterface  $clock  The time now.
     * @param  IntegrationKeyService  $keys  Whether a first-party frontend's marked key works.
     * @param  PasskeySetUpFlows  $passkeys  Notes a passkey's set-up, as the first-party operations do.
     * @param  AuthenticatorSetUpFlows  $authenticators  Begins an authenticator app's set-up, as the first-party operations do.
     * @param  RoleGrantReader  $holdings  Whether a person led to set one up holds a role, or only teaches a class.
     * @param  FrontendHome  $frontendHome  Where Done on a first set-up's recovery codes leads when nothing kept leads on.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private SecondFactorService $factors,
        private SecondFactorStep $step,
        private SecurityReauthentications $reauthentications,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
        private PasskeySetUpFlows $passkeys,
        private AuthenticatorSetUpFlows $authenticators,
        private RoleGrantReader $holdings,
        private FrontendHome $frontendHome,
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
        $person = $session->signedInPerson();
        $setUp = $this->factors->isSetUp($person);
        $led = $this->step->getSetUpStep($person) !== null;
        $forRole = $led && $this->holdings->of($person->id)->holdsAnySource();

        return $this->page('signIn.secondFactor.factors', [
            'authenticators' => $this->factors->authenticatorsOf($person),
            'passkeys' => $this->factors->passkeysOf($person),
            'unusedRecoveryCodes' => $setUp ? $this->factors->unusedRecoveryCodes($person) : 0,
            'setUp' => $setUp,
            'forRole' => $forRole,
            'forTeaching' => $led && ! $forRole,
            'linkProven' => $this->reauthentications->linkWaits($request, $session, SecurityChange::SecondFactor),
            'passkeyHereOnly' => $this->keys->anyMarkedKeyLive(),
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
        $refused = $this->reauthenticationRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $this->authenticators->begin($form, $session);
        AgainReturn::keepOn($form->session(), $session, $this->now());
        SetUpReturn::keepOn($form->session(), $session, $this->now());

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
        $refused = $this->reauthenticationRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $this->passkeys->note($form, $session);
        AgainReturn::keepOn($form->session(), $session, $this->now());
        SetUpReturn::keepOn($form->session(), $session, $this->now());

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
        $none = $this->factors->recoveryCodesRefusal($session->signedInPerson());
        if ($none !== null) {
            return $this->backTo(SecondFactorPagesAddresses::FACTORS, ['recoveryCodes' => $none->message]);
        }
        $refused = $this->reauthenticationRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $codes = $this->factors->ownRecoveryCodes($session->signedInPerson());
        if ($codes instanceof Refusal) {
            return $this->backTo(SecondFactorPagesAddresses::FACTORS, ['recoveryCodes' => $codes->message]);
        }
        KeptInBrowser::keepRecoveryCodes($form->session(), $session, $codes, false, $this->now());

        return $this->onTo(SecondFactorPagesAddresses::RECOVERY_CODES);
    }

    /**
     * The person's new recovery codes, shown this once. Where a client sent the person to give their
     * second factor again and they set one up instead, Done leads back to the client; where a sign-in led
     * them here to set up their first one on the way to a client or another sign-in page, and these codes
     * come with that first one, Done leads on there ({@see SetUpReturn}); where these codes come with a
     * first set-up and nothing kept leads on, as after the one-time link of `mh admin add` or an emailed
     * set-up link, Done leads to the first-party frontend's home, where they sign in ({@see FrontendHome}),
     * or to the factors page where no frontend is registered yet; where the way back to a client ran out
     * meanwhile, Done leads to the factors page, which says to go back to where they came from. Any other
     * Done leads to the factors page.
     * A set-up's confirm pressed again within seconds draws the same codes and the same Done once more
     * ({@see KeptInBrowser::recoveryCodesPressedAgain()}).
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function recoveryCodes(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $browser = $request->session();
        $shown = KeptInBrowser::recoveryCodesToShow($browser, $session, $this->now());
        if ($shown === null) {
            return $this->page('signIn.secondFactor.recoveryCodes', ['codes' => [], 'done' => SecondFactorPagesAddresses::FACTORS]);
        }
        $done = $shown['done'];
        $status = $shown['status'];
        if ($done === null) {
            $ranOut = AgainReturn::ranOut($browser, $session, $this->now());
            $done = AgainReturn::take($browser, $session, $this->now());
            $toSetUp = SetUpReturn::take($browser, $session, $this->now());
            if ($done === null && $ranOut) {
                $status = AgainReturn::LAPSED;
            } elseif ($done === null && $shown['firstSetUp']) {
                $done = $toSetUp ?? $this->frontendHome->address();
            }
            $done ??= SecondFactorPagesAddresses::FACTORS;
            KeptInBrowser::shownRecoveryCodes($browser, $done, $status, $this->now());
        }
        if ($status !== null) {
            $browser->flash('status', $status);
        }

        return $this->page('signIn.secondFactor.recoveryCodes', ['codes' => $shown['codes'], 'done' => $done]);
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
        $authenticator = $this->factors->findAuthenticator($session->signedInPerson(), $authenticatorId);
        if ($authenticator === null) {
            return $this->removedAlready($form, $session, $authenticatorId);
        }
        $refused = $this->reauthenticationRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $this->factors->removeAuthenticator($authenticator);

        return $this->removed($form, $session, $authenticatorId);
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
        $passkey = $this->factors->findPasskey($session->signedInPerson(), $passkeyId);
        if ($passkey === null) {
            return $this->removedAlready($form, $session, $passkeyId);
        }
        $refused = $this->reauthenticationRefusal($form, $session);
        if ($refused !== null) {
            return $refused;
        }
        $this->factors->removePasskey($passkey);

        return $this->removed($form, $session, $passkeyId);
    }

    /**
     * Back to the page once a factor is removed, saying what follows; the removal is noted for a second
     * press of the same form ({@see RemovedFactor}).
     *
     * @param  ChangeFactorRequest  $form  The form.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  string  $factorId  The removed factor's id, from the address.
     */
    private function removed(ChangeFactorRequest $form, SignInSession $session, string $factorId): RedirectResponse
    {
        $person = $session->signedInPerson();
        $status = match (true) {
            $this->factors->isSetUp($person) => 'It is removed.',
            $this->step->getSetUpStep($person) !== null && ! $this->holdings->of($person->id)->holdsAnySource() => 'It is removed. You have no second factor now, so you cannot take attendance for a class you teach until you set one up.',
            $this->step->getSetUpStep($person) !== null => 'It is removed. You have no second factor now, so your role\'s permissions are off until you set one up.',
            default => 'It is removed. You have no second factor now, so you sign in with one factor.',
        };
        RemovedFactor::note($form->session(), $session, $factorId, $status, $this->now());
        $form->session()->flash('status', $status);

        return $this->onTo(SecondFactorPagesAddresses::FACTORS);
    }

    /**
     * The answer for a factor the person does not have: a removal of it pressed again within seconds of
     * the first, in this browser and sign-in session, goes where the first did and says the same (R128);
     * any other is not found, as another person's factor is.
     *
     * @param  ChangeFactorRequest  $form  The form.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  string  $factorId  The factor's id, from the address.
     */
    private function removedAlready(ChangeFactorRequest $form, SignInSession $session, string $factorId): Response|RedirectResponse
    {
        $status = RemovedFactor::recall($form->session(), $session, $factorId, $this->now());
        if ($status === null) {
            return new Response('', 404);
        }
        $form->session()->flash('status', $status);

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
    private function reauthenticationRefusal(ChangeFactorRequest $form, SignInSession $session): ?RedirectResponse
    {
        $step = $this->step->getChangeStep($session, '/'.$form->path());
        if ($step !== null) {
            return $this->onTo($step);
        }
        $person = $session->signedInPerson();
        if ($this->factors->isSetUp($person)) {
            return null;
        }
        $checked = $this->reauthentications->check($form, $session, SecurityChange::SecondFactor, $form->currentPassword());
        if ($checked === PasswordCheck::TooShort) {
            return $this->tooShort(SecondFactorPagesAddresses::FACTORS, 'currentPassword');
        }
        if ($checked === PasswordCheck::Held) {
            return $this->backTo(SecondFactorPagesAddresses::FACTORS, ['currentPassword' => $this->reauthentications->heldWords($form, $session)]);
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
