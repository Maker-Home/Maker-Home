<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Requests\SignInPages\PageRequest;
use App\Http\Requests\SignInPages\PressRequest;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SecondFactorPages\SignInPresses;
use App\Services\SignInPages\SignIns;
use App\Support\Api\AddressFacts;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The second factor in a sign-in (docs/design.md SEC-2, API-13, API-14, D117): the page a browser is sent
 * to once a password or an emailed link has proven a person who has a second factor.
 *
 * Until the second factor is given the browser is not signed in: no sign-in session exists for it, and
 * the authorization address returns no code to a client. Only the browser whose first factor began the
 * sign-in can finish it, within a few minutes. Once it is given, the browser's sign-in session starts
 * with both factors and the browser goes back where it was sent from, as a sign-in with one factor does.
 * The answer is checked first, since a check counts and claims outside any transaction; then one
 * transaction starts the sign-in session, ends the one the browser held before and announces a new
 * device, so a failure anywhere in it leaves no session and the person is never left untold (MSG-2).
 *
 * A second press of the right answer within seconds (R96, R128) finds no sign-in in progress. The first
 * press, once that transaction has committed, leaves a note for those seconds ({@see SignInPresses}),
 * under the id the browser's session came with and the one it was given. A press that finds no sign-in
 * in progress looks for that note under its own session id, whether its cookie is the old one or the
 * new; where the note's answer is its own and that sign-in session is live, the browser is signed in to
 * it and sent to the same address. So only the same answer arriving twice is one answer: the old cookie
 * with any other answer signs nobody in, ends the note and is counted. Nothing is checked, counted or
 * started a second time.
 */
final readonly class SignInStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  SecondFactorPagesStep  $step  Checks the answer and finishes the sign-in.
     * @param  SignIns  $signIns  Signs the browser in.
     * @param  SignInPresses  $presses  The note a first press leaves, and its look-up.
     * @param  ConnectionInterface  $database  The one transaction a sign-in is finished in.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private SecondFactorPagesStep $step,
        private SignIns $signIns,
        private SignInPresses $presses,
        private ConnectionInterface $database,
    ) {
        parent::__construct($views, $redirect, $checks);
    }

    /**
     * The page, while the browser's sign-in waits for its second factor.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $signIn = SignInInProgress::of($request->session());
        $person = $signIn === null ? null : $this->step->personSigningIn($signIn);
        if ($signIn === null || $person === null || $person instanceof Refusal || $this->checks->waysFor($person) === []) {
            return $this->again($request);
        }

        return $this->stepPage($request->session(), $person, 'Your second factor', 'You have given your password or sign-in link. Now give your second factor to finish signing in.', SecondFactorPagesAddresses::SIGN_IN_STEP, startAgain: true);
    }

    /**
     * Drop the sign-in in progress and go back to the sign-in page, for a person who cannot give their
     * second factor now. It tells nobody anything the sign-in page does not.
     *
     * @param  PressRequest  $form  The press.
     */
    public function startAgain(PressRequest $form): RedirectResponse
    {
        SignInInProgress::forget($form->session());

        return $this->onTo(SignInPagesAddresses::SIGN_IN);
    }

    /**
     * Finish the sign-in with the answer.
     *
     * @param  PageRequest  $form  The form.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        $pressedWith = $form->session()->getId();
        $signIn = SignInInProgress::of($form->session());
        if ($signIn === null) {
            $pressed = $this->presses->recall($pressedWith, $way, $answer, AddressFacts::of($form)->callerAddress());

            return $pressed !== null && $this->signIns->signInAgain($form, $pressed['session']) ? $this->onTo($pressed['address']) : $this->again($form);
        }
        $person = $this->step->personSigningIn($signIn);
        if ($person instanceof Refusal) {
            return $this->again($form);
        }
        $checked = $this->step->check($person, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return $this->wrong(SecondFactorPagesAddresses::SIGN_IN_STEP, $checked);
        }
        $device = $this->signIns->deviceOf($form);
        $from = AddressFacts::of($form)->callerAddress();
        $session = $this->database->transaction(function () use ($form, $signIn, $way, $device, $from): SignInSession|Refusal {
            $session = $this->step->finishSignIn($signIn, $way->signInFactor(), $device, $from);
            if (! $session instanceof Refusal) {
                $this->signIns->signIn($form, $session);
            }

            return $session;
        });
        if ($session instanceof Refusal) {
            return $session->code === RefusalCode::NoCredential ? $this->again($form) : $this->wrong(SecondFactorPagesAddresses::SIGN_IN_STEP, $session);
        }
        SignInInProgress::forget($form->session());
        $address = $this->signIns->returnAddress($form);
        $this->presses->note([$pressedWith, $form->session()->getId()], $way, $answer, $session->id, $address);

        return $this->onTo($address);
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return 'signIn';
    }

    /**
     * Send the browser to sign in again: its sign-in in progress is gone, has run out or cannot be
     * finished.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    private function again(Request $request): RedirectResponse
    {
        if (SignInInProgress::of($request->session()) !== null) {
            $request->session()->flash('status', 'That sign-in has run out. Sign in again.');
        }
        SignInInProgress::forget($request->session());

        return $this->onTo(SignInPagesAddresses::SIGN_IN);
    }
}
