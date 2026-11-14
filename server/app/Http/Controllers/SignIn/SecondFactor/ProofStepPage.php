<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Requests\SignInPages\PageRequest;
use App\Models\SignIn\FreshProof;
use App\Services\SignInPages\FreshProofWords;
use App\Services\SignInPages\ProofGiving;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SignInPages\ProofOutcome;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The second factor in a fresh proof (docs/design.md SEC-59, SEC-2): a person who has a second factor
 * proves again with it, an admin and a member alike, and with nothing else.
 *
 * The page says in the server's own words what is about to be done, as the proof's own page does. Only
 * the browser signed in to the session that asked for the proof can give it. Once the factor is proven
 * on that session the proof is given, on the session the pages' guard holds for the browser, and the
 * browser goes back to the address the client gave, with its state. A browser that is not signed in to
 * the proof's session, while the proof still waits, is sent back to the client with the state and
 * `error=signInNeeded`, so the person signs in again there and the client asks again (SEC-59, R91); a
 * proof that does not wait any more is answered with the page that says a link does not work. A second
 * press of the right answer, within seconds, is sent back to the client as the first was ({@see SecondPress}).
 * A proof a first-party frontend asked with no address to come back to is not given here. Every rule of
 * it is {@see ProofGiving}'s.
 */
final readonly class ProofStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  ProofGiving  $giving  Finds the proof, checks the answer and gives it.
     * @param  FreshProofWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  SecondFactorStates  $factors  Whether they have a second factor.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private ProofGiving $giving,
        private FreshProofWords $words,
        private SignInAccounts $accounts,
        private SecondFactorStates $factors,
    ) {
        parent::__construct($views, $redirect, $checks);
    }

    /**
     * The page, while the proof waits on the browser's session.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $proofId  The proof's id, from the address.
     */
    public function show(Request $request, string $proofId): Response|RedirectResponse
    {
        $waiting = $this->giving->waiting($request, $proofId);
        $proof = $waiting->answer;
        $person = $proof instanceof FreshProof ? $this->accounts->ofProof($proof) : null;
        if (! $proof instanceof FreshProof || $person === null) {
            return $this->onTo($waiting->next ?? SignInPagesAddresses::LINK_NOT_WORKING);
        }
        if (! $this->factors->isSetUp($person)) {
            return $this->onTo(SignInPagesAddresses::FRESH_PROOF.$proof->public_id);
        }

        return $this->stepPage(
            $request->session(),
            $person,
            'Confirm it is you',
            'Give your second factor to confirm you are about to do this:',
            SecondFactorPagesAddresses::PROOF_STEP.$proof->public_id,
            $this->words->action($proof),
            $this->words->records($proof),
        );
    }

    /**
     * Give the proof with the answer.
     *
     * @param  PageRequest  $form  The form, whose route names the proof.
     * @param  SecondFactorKind  $way  What the person answered with.
     * @param  string  $answer  The code, or the browser's credential.
     * @param  ?string  $ceremony  The passkey's challenge, as kept.
     */
    #[\Override]
    protected function answered(PageRequest $form, SecondFactorKind $way, #[\SensitiveParameter] string $answer, ?string $ceremony): RedirectResponse
    {
        $proofId = $form->route('proofId');
        if (! is_string($proofId)) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->answer($this->giving->bySecondFactor($form, $proofId, $way, $answer, $ceremony));
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return ProofGiving::STEP;
    }

    /**
     * Where the flow's outcome sends the browser: back to the step with what was not right, where it
     * says so, and otherwise on to its address.
     *
     * @param  ProofOutcome  $outcome  The flow's outcome.
     */
    private function answer(ProofOutcome $outcome): RedirectResponse
    {
        $next = $outcome->next ?? SignInPagesAddresses::LINK_NOT_WORKING;

        return $outcome->back && $outcome->answer instanceof Refusal ? $this->wrong($next, $outcome->answer) : $this->onTo($next);
    }
}
