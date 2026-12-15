<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\FrontendSignIn\SecondFactorStepType;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\SignInPages\PageRequest;
use App\Services\SecondFactorPages\StepFlows;
use App\Services\SignInPages\SignInPageChallenges;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SecondFactorPages\StepOutcome;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The second factor before a set-up or reset link sets a password (docs/design.md SEC-2, SEC-20, SEC-61):
 * a person who has a second factor gives it before the mailbox alone can replace their password and sign
 * them out everywhere.
 *
 * The page works off the link the browser opened, which stays unused: once the answer is right it is
 * kept in the browser's session for that link, for a few minutes, and the browser goes back to the page
 * that chooses the password, which sets it, uses the link up and signs the person in with both factors.
 * The answer is counted against the person, as at the sign-in step. While the factor is kept for the
 * link, an answer pressed again goes on to that page with nothing checked or counted (R128). Those rules
 * are the step's flow ({@see StepFlows}), which a first-party operation calls as well: the page draws
 * what the flow offers and goes where its outcome says.
 */
final readonly class LinkStepPage extends StepPageController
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
     * The page, while the link the browser opened still works and its person has a second factor.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $begun = $this->flows->begin($request, SecondFactorStepType::Link);
        if ($begun instanceof StepOutcome) {
            return $this->goOn($request, $begun);
        }

        return $this->offeredPage($begun, 'Verify it\'s you', 'Before this link continues, verify with your second factor.', SecondFactorPagesUrls::LINK_STEP, challenge: $this->challenges->for($request));
    }

    /**
     * Keep the second factor for the link, once the answer is right.
     *
     * @param  PageRequest  $form  The form.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        return $this->goOn($form, $this->flows->answer($form, SecondFactorStepType::Link, $way, $answer, $ceremony, $form->challengeAnswer()));
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return SecondFactorStepType::Link->value;
    }
}
