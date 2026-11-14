<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\SecondFactor\NewAuthenticatorRequest;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\QrCodeSvg;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SetUpReturn;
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
 * Setting up an authenticator app (docs/design.md SEC-2, D170): the page shows the new secret, as text
 * and as a QR code the server draws, and takes the first code the app makes from it.
 *
 * The secret is shown only in the browser that began the set-up, while it waits there, and only the
 * first time the page is drawn: a later load, and the page after a wrong code, show the form for the code
 * alone, with the way to start again. Nothing is stored and nothing counts until the first code is
 * confirmed. Once it is, the app is set up, the code counts as the second factor proven in the browser's
 * sign-in session, the secret leaves the browser's session, and the person's new recovery codes are shown,
 * once. A form drawn for a set-up that a newer one in another tab replaced is sent back, its code not
 * checked or counted.
 *
 * The same form pressed again once the set-up is done goes to the page that shows the new recovery codes
 * (R128). A set-up begun while the person had no second factor, on the password alone, is not finished
 * once they have one, set up meanwhile elsewhere, which the set-up reads under the person's lock as it
 * stores the factor: it is forgotten and the browser goes to the step before a change, where the second
 * factor is given first (SEC-59).
 */
final readonly class AuthenticatorPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in.
     * @param  SecondFactorService  $factors  Sets the app up.
     * @param  SecondFactorStep  $step  The step before a change, where a set-up begun on the password alone goes once the person has a factor.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private SecondFactorService $factors,
        private SecondFactorStep $step,
        private ClockInterface $clock,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page, while a set-up waits in this browser.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $waiting = WaitingSetUp::authenticatorOf($request->session(), $session, $this->now());
        if ($waiting === null) {
            return $this->onTo(SecondFactorPagesAddresses::FACTORS);
        }

        $first = WaitingSetUp::drawSecretOnce($request->session());

        return $this->page('signIn.secondFactor.authenticator', [
            'setUp' => WaitingSetUp::idOf($request->session(), $session, $this->now()),
            'secret' => $first ? implode(' ', str_split($waiting->secret, 4)) : null,
            'qrCode' => $first ? QrCodeSvg::of($waiting->setUpAddress, 'A QR code for your authenticator app to scan')->markup : null,
        ]);
    }

    /**
     * Confirm the app with its first code.
     *
     * @param  NewAuthenticatorRequest  $form  What the person calls it, and the code.
     */
    public function confirm(NewAuthenticatorRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $pressedAgain = $this->pressedAgain($form, $session);
        if ($pressedAgain !== null) {
            return $pressedAgain;
        }
        $replaced = WaitingSetUp::otherThan($form->session(), $session, $form->setUpId(), $this->now());
        if ($replaced !== null) {
            return $this->replacedBy($form, $replaced);
        }
        $hadSecondFactor = ! WaitingSetUp::begunWithoutSecondFactor($form->session(), $session, $this->now());
        $waiting = WaitingSetUp::authenticatorOf($form->session(), $session, $this->now());
        if ($waiting === null) {
            return $this->onTo(SecondFactorPagesAddresses::FACTORS);
        }
        $setUp = $this->factors->setUpAuthenticator($session->signedInPerson(), $form->name(), $waiting->secret, $form->code(), $session, $hadSecondFactor);
        if ($setUp instanceof Refusal && $setUp->code === RefusalCode::FreshProofNeeded) {
            return $this->givenFirst($form, $session);
        }
        if ($setUp instanceof Refusal) {
            return $this->backTo(SecondFactorPagesAddresses::AUTHENTICATOR, $setUp->fields !== [] ? $setUp->fields : ['code' => $setUp->message], ['name' => $form->name()]);
        }
        WaitingSetUp::forget($form->session());
        KeptInBrowser::keepRecoveryCodes($form->session(), $session, $setUp->recoveryCodes, ! $hadSecondFactor, $this->now());
        AgainReturn::keepOn($form->session(), $session, $this->now());
        SetUpReturn::keepOn($form->session(), $session, $this->now());

        return $this->onTo(SecondFactorPagesAddresses::RECOVERY_CODES);
    }

    /**
     * Where a press of the form that arrives once the set-up is done goes: to the page that shows the new
     * recovery codes, while no set-up waits and they wait to be shown to this sign-in session or were shown
     * to it moments ago, so a double press shows them and the same Done (R128); null otherwise.
     *
     * @param  Request  $form  The form's request, with the browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     */
    private function pressedAgain(Request $form, SignInSession $session): ?RedirectResponse
    {
        return WaitingSetUp::idOf($form->session(), $session, $this->now()) === null && KeptInBrowser::recoveryCodesPressedAgain($form->session(), $session, $this->now())
            ? $this->onTo(SecondFactorPagesAddresses::RECOVERY_CODES)
            : null;
    }

    /**
     * Where a set-up begun on the password alone goes once the person has a second factor, set up
     * meanwhile elsewhere: it is forgotten, and the browser goes to the step before a change (SEC-59).
     *
     * @param  Request  $form  The form's request, with the browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     */
    private function givenFirst(Request $form, SignInSession $session): RedirectResponse
    {
        WaitingSetUp::forget($form->session());

        return $this->onTo($this->step->forChange($session, SecondFactorPagesAddresses::AUTHENTICATOR) ?? SecondFactorPagesAddresses::FACTORS);
    }

    /**
     * Send a form drawn for a set-up that is not the one waiting to the page of the one that waits,
     * saying a newer one replaced it, or to the factors page when none waits.
     *
     * @param  Request  $form  The form's request, with the browser's session.
     * @param  string  $address  Where {@see WaitingSetUp::otherThan()} sends it.
     */
    private function replacedBy(Request $form, string $address): RedirectResponse
    {
        if ($address !== SecondFactorPagesAddresses::FACTORS) {
            $form->session()->flash('status', WaitingSetUp::REPLACED);
        }

        return $this->onTo($address);
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
