<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddresses;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\PasswordCheck;
use App\Http\Controllers\SignIn\FreshProofPage;
use App\Http\Requests\SignInPages\PageRequest;
use App\Http\Requests\SignInPages\ProofPasswordRequest;
use App\Http\Requests\SignInPages\SecondFactor\AgainRequest;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SignIn\ClientService;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Services\SignInPages\PasswordProofs;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SecondFactorPages\SetUpReturn;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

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
 * that person is a role holder with no second factor, and is sent to set one up.
 */
final readonly class AgainStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  SecondFactorPagesStep  $step  Checks the answer, recording it on the session.
     * @param  SecondFactorStep  $setUp  Whether a person who has no second factor must set one up.
     * @param  SecondFactorStates  $factors  Whether the person has a second factor.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     * @param  ClientService  $clients  The registered clients.
     * @param  DevelopmentSignIns  $development  Whether the person is the sample admin, here.
     * @param  PasswordProofs  $passwords  Checks the sample admin's password, counting guesses.
     * @param  SignInAddresses  $signInAddresses  What a wrong password counts against.
     * @param  SignInSessions  $sessions  Records the development sign-in again.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private SecondFactorPagesStep $step,
        private SecondFactorStep $setUp,
        private SecondFactorStates $factors,
        private SignIns $signIns,
        private ClientService $clients,
        private DevelopmentSignIns $development,
        private PasswordProofs $passwords,
        private SignInAddresses $signInAddresses,
        private SignInSessions $sessions,
        private ClockInterface $clock,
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
        $browser = $this->signIns->current();
        if ($sent !== null) {
            $client = $this->clients->find($sent['client']);
            if ($client === null || ! $client->isRegistered() || ! in_array($sent['returnAddress'], $client->redirect_uris, true)) {
                return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
            }
            if ($browser === null) {
                return $this->onTo(AgainReturn::to($sent['returnAddress'], ['state' => $sent['state'], 'error' => FreshProofPage::SIGN_IN_NEEDED]));
            }
            AgainReturn::keep($form->session(), $browser, $sent['returnAddress'], $sent['state'], $this->now());
        }
        $back = $browser === null ? null : AgainReturn::waiting($form->session(), $browser, $this->now());
        if ($browser === null || $back === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $person = $browser->person;
        if ($this->development->isSampleAdminHere($person)) {
            return $this->page('signIn.secondFactor.againPassword', ['base' => SecondFactorPagesAddresses::AGAIN]);
        }
        if (! $this->factors->isSetUp($person)) {
            $setUp = $this->setUp->forSetUp($person);
            if ($setUp === null) {
                SetUpReturn::forget($form->session());

                return $this->onTo((string) AgainReturn::take($form->session(), $browser, $this->now()));
            }
            $form->session()->flash('status', 'Your role\'s powers start once you set up a second factor. Set one up here, and you go straight back.');

            return $this->onTo($setUp);
        }

        return $this->stepPage(
            $form->session(),
            $person,
            'Your second factor again',
            'Your role\'s powers have paused. Give your second factor to bring them back, and you go straight back.',
            SecondFactorPagesAddresses::AGAIN,
        );
    }

    /**
     * The sample admin's password on a developer's machine, in place of the second factor they do not have.
     *
     * @param  ProofPasswordRequest  $form  The password.
     */
    public function password(ProofPasswordRequest $form): RedirectResponse
    {
        $browser = $this->signIns->current();
        $back = $browser === null ? null : AgainReturn::waiting($form->session(), $browser, $this->now());
        if ($browser === null || $back === null || ! $this->development->isSampleAdminHere($browser->person)) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $person = $browser->person;
        $countedAs = $this->signInAddresses->of($person)->value ?? '';
        $checked = $this->passwords->check($form, $person, $countedAs, $form->password());
        if ($checked === PasswordCheck::Held) {
            return $this->backTo(SecondFactorPagesAddresses::AGAIN, ['password' => $this->passwords->heldWords($form, $countedAs)]);
        }
        if ($checked === PasswordCheck::Wrong || ! $this->development->appliesTo($person, $form->password())) {
            return $this->backTo(SecondFactorPagesAddresses::AGAIN, ['password' => 'That is not your password.']);
        }
        $this->sessions->prove($browser, SignInFactor::DevelopmentSignIn);
        SetUpReturn::forget($form->session());

        return $this->onTo((string) AgainReturn::take($form->session(), $browser, $this->now()));
    }

    /**
     * Record the answer on the browser's session and send the browser back, once it is right.
     *
     * @param  PageRequest  $form  The form.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        $browser = $this->signIns->current();
        if ($browser === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $pressed = SecondPress::recall($form->session(), $this->stepName(), $browser->public_id, $this->now());
        if ($pressed !== null) {
            return $this->onTo($pressed);
        }
        $back = AgainReturn::waiting($form->session(), $browser, $this->now());
        if ($back === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $checked = $this->step->check($browser, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return $this->wrong(SecondFactorPagesAddresses::AGAIN, $checked);
        }
        AgainReturn::take($form->session(), $browser, $this->now());
        SetUpReturn::forget($form->session());
        SecondPress::note($form->session(), $this->stepName(), $browser->public_id, $back, $this->now());

        return $this->onTo($back);
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return 'again';
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
