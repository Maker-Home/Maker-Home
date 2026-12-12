<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SignIn\SecondFactorStep;
use App\Http\Controllers\SignIn\SignInPageController;
use App\Http\Requests\SignInPages\SecondFactor\NewPasskeyRequest;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactorPages\PasskeySetUpFlows;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\PasskeySetUpOutcome;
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
 * Registering a passkey or security key (docs/design.md SEC-2, D117, D170): the page hands the
 * registration's options to the pages' one script, which asks the browser to make the credential and
 * sends it back in the form, with what the person calls it.
 *
 * The options are made each time the page is drawn, for the person, leaving out what they have
 * registered already, and kept in the browser's server-side session for their one answer. Once the
 * passkeys library has verified and stored the credential, it counts as the second factor proven in the
 * browser's sign-in session, and the person's new recovery codes are shown, once. A form drawn for a
 * registration that a newer set-up in another tab replaced is sent back, its answer not checked.
 *
 * The same form pressed again once the set-up is done goes to the page that shows the new recovery codes
 * (R128). A set-up begun while the person had no second factor, on the password alone, is not finished
 * once they have one, set up meanwhile elsewhere, which the set-up reads under the person's lock as it
 * stores the factor: it is forgotten and the browser goes to the step before a change, where the second
 * factor is given first (SEC-59).
 *
 * Every step of making the passkey is {@see PasskeySetUpFlows}', which the first-party operations call
 * too: the page keeps only its return addresses and the codes it shows once.
 */
final readonly class PasskeyPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in.
     * @param  PasskeySetUpFlows  $setUps  Makes the options and registers the passkey.
     * @param  SecondFactorStep  $step  The step before a change, where a set-up begun on the password alone goes once the person has a factor.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private PasskeySetUpFlows $setUps,
        private SecondFactorStep $step,
        private ClockInterface $clock,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page, while a registration waits in this browser.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $ceremony = $this->setUps->options($request, $session);
        if ($ceremony === null) {
            return $this->onTo(SecondFactorPagesAddresses::FACTORS);
        }

        return $this->page('signIn.secondFactor.passkey', [
            'setUp' => WaitingSetUp::idOf($request->session(), $session, $this->now()),
            'options' => json_encode($ceremony->forBrowser, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'script' => SecondFactorPagesAddresses::passkeyScript(),
        ]);
    }

    /**
     * Register the credential the browser made.
     *
     * @param  NewPasskeyRequest  $form  What the person calls it, and the browser's credential.
     */
    public function register(NewPasskeyRequest $form): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $pressedAgain = $this->pressedAgain($form, $session);
        if ($pressedAgain !== null) {
            return $pressedAgain;
        }
        $firstFactor = WaitingSetUp::begunWithoutSecondFactor($form->session(), $session, $this->now());
        $outcome = $this->setUps->registered($form, $session, $form->name(), $form->answer(), $form->setUpId());
        $setUp = $outcome->answer;
        if ($setUp instanceof Refusal) {
            return $this->refused($form, $session, $outcome, $setUp);
        }
        KeptInBrowser::keepRecoveryCodes($form->session(), $session, $setUp->recoveryCodes, $firstFactor, $this->now());
        AgainReturn::keepOn($form->session(), $session, $this->now());
        SetUpReturn::keepOn($form->session(), $session, $this->now());

        return $this->onTo($outcome->next);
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
     * Where a registration that was refused sends the browser: back to the form with the refusal's words,
     * the name kept; to the step before the change, for a set-up begun on the password alone by a person
     * who has a second factor now (SEC-59); or on to the set-up that waits, saying a newer one replaced
     * the one the form was drawn for where one did, or to the factors page.
     *
     * @param  NewPasskeyRequest  $form  The form, with the browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  PasskeySetUpOutcome  $outcome  The flow's outcome.
     * @param  Refusal  $refusal  Its refusal.
     */
    private function refused(NewPasskeyRequest $form, SignInSession $session, PasskeySetUpOutcome $outcome, Refusal $refusal): RedirectResponse
    {
        if ($outcome->back) {
            return $this->backTo($outcome->next, $refusal->fields !== [] ? $refusal->fields : ['passkey' => $refusal->message], ['name' => $form->name()]);
        }
        if ($outcome->factorFirst) {
            return $this->onTo($this->step->getChangeStep($session, $outcome->next) ?? SecondFactorPagesAddresses::FACTORS);
        }
        if ($outcome->notice !== null) {
            $form->session()->flash('status', $outcome->notice);
        }

        return $this->onTo($outcome->next);
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
