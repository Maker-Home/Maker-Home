<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorType;
use App\Http\Requests\SignInPages\PageRequest;
use App\Models\SignIn\Reauthentication;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\ReauthenticationWords;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SignInPages\ReauthenticationOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The second factor in a reauthentication (docs/design.md SEC-59, SEC-2): a person who has a second factor
 * proves again with it, an admin and a member alike, and with nothing else.
 *
 * The page says in the server's own words what is about to be done, as the reauthentication's own page does. Only
 * the browser signed in to the session that asked for the reauthentication can give it. Once the factor is proven
 * on that session the reauthentication is given, on the session the pages' guard holds for the browser, and the
 * browser goes back to the address the client gave, with its state. A browser that is not signed in to
 * the reauthentication's session, while the reauthentication still waits, is sent back to the client with the state and
 * `error=signInNeeded`, so the person signs in again there and the client asks again (SEC-59, R91); a
 * reauthentication that does not wait any more is answered with the page that says a link does not work. A second
 * press of the right answer, within seconds, is sent back to the client as the first was ({@see SecondPress}).
 * A reauthentication a first-party frontend asked with no address to come back to is not given here. Every rule of
 * it is {@see Reauthenticating}'s.
 */
final readonly class ReauthenticationStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  Reauthenticating  $reauthenticating  Finds the reauthentication, checks the answer and gives it.
     * @param  ReauthenticationWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  SecondFactorStates  $factors  Whether they have a second factor.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private Reauthenticating $reauthenticating,
        private ReauthenticationWords $words,
        private SignInAccounts $accounts,
        private SecondFactorStates $factors,
    ) {
        parent::__construct($views, $redirect, $checks);
    }

    /**
     * The page, while the reauthentication waits on the browser's session.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $reauthenticationId  The reauthentication's id, from the address.
     */
    public function show(Request $request, string $reauthenticationId): Response|RedirectResponse
    {
        $waiting = $this->reauthenticating->waiting($request, $reauthenticationId);
        $reauthentication = $waiting->result;
        $person = $reauthentication instanceof Reauthentication ? $this->accounts->ofReauthentication($reauthentication) : null;
        if (! $reauthentication instanceof Reauthentication || $person === null) {
            return $this->onTo($waiting->next ?? SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if (! $this->factors->isSetUp($person)) {
            return $this->onTo(SignInPagesAddresses::REAUTHENTICATION.$reauthentication->public_id);
        }

        return $this->stepPage(
            $request->session(),
            $person,
            'Confirm it is you',
            'Verify with your second factor to confirm you are about to do this:',
            SecondFactorPagesAddresses::REAUTHENTICATION_STEP.$reauthentication->public_id,
            $this->words->action($reauthentication),
            $this->words->records($reauthentication),
        );
    }

    /**
     * Give the reauthentication with the answer.
     *
     * @param  PageRequest  $form  The form, whose route names the reauthentication.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorType $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        $reauthenticationId = $form->route('reauthenticationId');
        if (! is_string($reauthenticationId)) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->respond($this->reauthenticating->bySecondFactor($form, $reauthenticationId, $way, $answer, $ceremony));
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return Reauthenticating::STEP;
    }

    /**
     * Where the flow's outcome sends the browser: back to the step with what was not right, where it
     * says so, and otherwise on to its address.
     *
     * @param  ReauthenticationOutcome  $outcome  The flow's outcome.
     */
    private function respond(ReauthenticationOutcome $outcome): RedirectResponse
    {
        $next = $outcome->next ?? SignInPagesAddresses::LINK_NOT_WORKING;

        return $outcome->back && $outcome->result instanceof Refusal ? $this->wrong($next, $outcome->result) : $this->onTo($next);
    }
}
