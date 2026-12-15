<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\FrontendSignIn\SecondFactorStepType;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\SignInPages\PageRequest;
use App\Http\Requests\SignInPages\PressRequest;
use App\Services\SecondFactorPages\SignInPresses;
use App\Services\SecondFactorPages\StepFlows;
use App\Services\SignInPages\SignInPageChallenges;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SecondFactorPages\StepOutcome;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesUrls;
use Illuminate\Contracts\View\Factory;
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
 * started a second time. Those rules are the step's flow ({@see StepFlows}), which a first-party
 * operation calls as well: the page draws what the flow offers and goes where its outcome says.
 */
final readonly class SignInStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  StepFlows  $flows  The step's rules: what it offers, and where an answer leaves the browser.
     * @param  SignInPageChallenges  $challenges  The check the page draws while the step asks one.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private StepFlows $flows,
        private SignInPageChallenges $challenges,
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
        $begun = $this->flows->begin($request, SecondFactorStepType::SignIn);
        if ($begun instanceof StepOutcome) {
            return $this->goOn($request, $begun);
        }

        return $this->offeredPage($begun, 'Verify it\'s you', 'Finish signing in with your second factor.', SecondFactorPagesUrls::SIGN_IN_STEP, startAgain: true, challenge: $this->challenges->for($request));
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

        return $this->onTo(SignInPagesUrls::SIGN_IN);
    }

    /**
     * Finish the sign-in with the answer.
     *
     * @param  PageRequest  $form  The form.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        return $this->goOn($form, $this->flows->answer($form, SecondFactorStepType::SignIn, $way, $answer, $ceremony, $form->challengeAnswer()));
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return SecondFactorStepType::SignIn->value;
    }
}
