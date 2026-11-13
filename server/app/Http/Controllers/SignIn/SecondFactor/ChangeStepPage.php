<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Requests\SignInPages\PageRequest;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactorPages\ChangeProof;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

/**
 * The second factor before a change on the security page (docs/design.md SEC-59, SEC-2): a person who
 * has a second factor gives it before they change their password, their sign-in address or their second
 * factors, each time.
 *
 * Once it is proven on the browser's sign-in session, it is kept in the browser's session for one change,
 * for a few minutes ({@see ChangeProof}), and the browser goes back to the page the change is made on,
 * where the person makes it.
 */
final readonly class ChangeStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  SecondFactorPagesStep  $step  Checks the answer.
     * @param  SecondFactorStates  $factors  Whether the person has a second factor.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private SecondFactorPagesStep $step,
        private SecondFactorStates $factors,
        private SignIns $signIns,
        private ClockInterface $clock,
    ) {
        parent::__construct($views, $redirect, $checks);
    }

    /**
     * The page, for a signed-in browser whose person has a second factor.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        if (! $this->factors->isSetUp($session->person)) {
            return $this->onTo(SignInPagesAddresses::SECURITY);
        }

        return $this->stepPage($request->session(), $session->person, 'Confirm it is you', 'Give your second factor before you make a change to how you sign in. It counts for one change.', SecondFactorPagesAddresses::CHANGE_STEP);
    }

    /**
     * Keep the proof for one change, once the answer is right.
     *
     * @param  PageRequest  $form  The form.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        $session = $this->signIns->current();
        if ($session === null) {
            return $this->redirect->guest(SignInPagesAddresses::SIGN_IN);
        }
        $checked = $this->step->check($session, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return $this->wrong(SecondFactorPagesAddresses::CHANGE_STEP, $checked);
        }
        ChangeProof::keep($form->session(), $session, CarbonImmutable::instance($this->clock->now())->utc());
        $form->session()->flash('status', 'Thank you. Now make your change: your second factor counts for one change, in the next '.intdiv(ChangeProof::LIFE_SECONDS, 60).' minutes.');

        return $this->onTo(ChangeProof::returnAddress($form->session(), SignInPagesAddresses::SECURITY));
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return 'change';
    }
}
