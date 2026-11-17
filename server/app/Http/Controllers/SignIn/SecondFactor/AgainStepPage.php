<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\SecondFactorAgainState;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\SignInPages\PageRequest;
use App\Http\Requests\SignInPages\ReauthenticationPasswordRequest;
use App\Http\Requests\SignInPages\SecondFactor\AgainRequest;
use App\Services\SecondFactorPages\AgainFlows;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Services\SignInPages\SignIns;
use App\Support\SecondFactorPages\AgainOutcome;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The second factor given again (docs/design.md SEC-21, SEC-2, R127): a client sends a signed-in person
 * here, with its id, a return address it registered and its state, when a call was refused as
 * `secondFactorNeeded`. A client that is not registered, or an address it did not register exactly, gets
 * the page that says a link does not work: nothing is asked and nothing is sent back.
 *
 * The step proves the sign-in session the browser holds at the pages. It is not told which session the
 * client's token names, so where the two differ the client's half ends the round trip. A browser not
 * signed in at the pages is offered no sign-in here, which would start a session the token does not
 * name: it goes back to the client with the state and `error=signInNeeded`, and nothing is proven.
 *
 * A browser signed in is shown the step's page, which says that giving the second factor brings the
 * role's powers back. A right answer is recorded on the browser's sign-in session by the check, as on
 * every step, and the browser goes back with the state; a wrong one is counted on that session's count
 * where the factor was proven before (R98). A person who holds a role and has no second factor is sent
 * to set one up, the way back waiting in the browser's session ({@see AgainReturn}), and setting it up
 * proves it on the session; one who holds no role and has none is sent back at once. The sample admin of
 * a developer's machine has no second factor: there, and only where {@see DevelopmentSignIns} says the
 * person is the sample admin, the page asks for the password, and the sample password records the
 * development sign-in on the session again, which brings the powers back as the sign-in did. Anywhere else
 * that person is a role holder with no second factor, and is sent to set one up. Every rule of it is
 * {@see AgainFlows}'s; the page draws, and goes where the flow's outcome says.
 */
final readonly class AgainStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  AgainFlows  $flows  Keeps the way back, asks, checks and records the answer.
     * @param  SignIns  $signIns  The session the browser is signed in to, whose person the page asks.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private AgainFlows $flows,
        private SignIns $signIns,
    ) {
        parent::__construct($views, $redirect, $checks);
    }

    /**
     * The page a client sends the browser to, or the step's own forms send it back to.
     *
     * @param  AgainRequest  $form  The client, its return address and its state; none from the step's own forms.
     */
    public function show(AgainRequest $form): Response|RedirectResponse
    {
        $sent = $form->sent();
        $stopped = $sent === null ? null : $this->flows->keepWayBack($form, $sent['client'], $sent['returnAddress'], $sent['state']);
        if ($stopped !== null) {
            return $this->onTo($stopped->next ?? SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $begun = $this->flows->begin($form);
        if ($begun->state === SecondFactorAgainState::SetUpDue) {
            $form->session()->flash('status', 'Your admin access starts once you set up a second factor. Set one up here, and you go straight back.');
        }
        if ($begun->state !== SecondFactorAgainState::Ask) {
            return $this->onTo($begun->next ?? SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if ($begun->ways === [AuthenticationWay::Password]) {
            return $this->page('signIn.secondFactor.againPassword', ['base' => SecondFactorPagesAddresses::AGAIN]);
        }
        $person = $this->signIns->current()?->person;
        if ($person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->stepPage(
            $form->session(),
            $person,
            'Verify with your second factor',
            'Your admin session has expired. Verify with your second factor to restore your admin access, and you go straight back.',
            SecondFactorPagesAddresses::AGAIN,
        );
    }

    /**
     * The sample admin's password on a developer's machine, in place of the second factor they do not have.
     *
     * @param  ReauthenticationPasswordRequest  $form  The password.
     */
    public function password(ReauthenticationPasswordRequest $form): RedirectResponse
    {
        return $this->answer($this->flows->byPassword($form, $form->password()));
    }

    /**
     * Record the answer on the browser's session and send the browser back, once it is right.
     *
     * @param  PageRequest  $form  The form.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        return $this->answer($this->flows->give($form, $way, $answer, $ceremony));
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return AgainFlows::STEP;
    }

    /**
     * Where the flow's outcome sends the browser: back to the form with what was not right, where it
     * says so, and otherwise on to its address.
     *
     * @param  AgainOutcome  $outcome  The flow's outcome.
     */
    private function answer(AgainOutcome $outcome): RedirectResponse
    {
        $next = $outcome->next ?? SignInPagesAddresses::LINK_NOT_WORKING;

        return $outcome->back && $outcome->refusal !== null ? $this->wrong($next, $outcome->refusal) : $this->onTo($next);
    }
}
