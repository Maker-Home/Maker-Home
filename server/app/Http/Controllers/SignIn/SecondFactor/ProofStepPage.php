<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\FreshProofs;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Requests\SignInPages\PageRequest;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Services\SignInPages\FreshProofWords;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignIns;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\ConnectionInterface;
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
 * on that session the proof is given, in the same transaction, and the browser goes back to the address
 * the client gave, with its state. A proof that does not wait any more is answered as the proof's own
 * page answers it.
 */
final readonly class ProofStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  ConnectionInterface  $database  The transaction a proof is given in.
     * @param  SecondFactorPagesStep  $step  Checks the answer and gives the proof.
     * @param  FreshProofs  $proofs  Finds the proof.
     * @param  FreshProofWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  SecondFactorStates  $factors  Whether they have a second factor.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private ConnectionInterface $database,
        private SecondFactorPagesStep $step,
        private FreshProofs $proofs,
        private FreshProofWords $words,
        private SignInAccounts $accounts,
        private SecondFactorStates $factors,
        private SignIns $signIns,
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
        [$proof, $person] = $this->awaiting($proofId);
        if ($proof === null || $person === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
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
        $browser = $this->signIns->current();
        [$proof, $person] = is_string($proofId) ? $this->awaiting($proofId) : [null, null];
        if ($proof === null || $person === null || $browser === null) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $given = $this->database->transaction(function () use ($browser, $way, $answer, $ceremony, $proof): FreshProof|Refusal|string {
            $checked = $this->step->check($browser, $way, $answer, $ceremony);
            if ($checked instanceof Refusal) {
                return $checked;
            }
            $given = $this->step->finishProof($proof, $way->signInFactor());

            return $given instanceof Refusal ? SignInPagesAddresses::LINK_NOT_WORKING : $given;
        });
        if (is_string($given)) {
            return $this->onTo($given);
        }
        if ($given instanceof Refusal) {
            return $this->wrong(SecondFactorPagesAddresses::PROOF_STEP.$proof->public_id, $given);
        }
        $address = $given->return_address;

        return $this->onTo($address.(str_contains($address, '?') ? '&' : '?').http_build_query(['state' => $given->state]));
    }

    /**
     * The step's name.
     */
    #[\Override]
    protected function stepName(): string
    {
        return 'proof';
    }

    /**
     * A proof waiting to be given by the browser's own sign-in session, with the person who gives it;
     * nulls when either is not there.
     *
     * @param  string  $proofId  The proof's id.
     * @return array{0: ?FreshProof, 1: ?Person}
     */
    private function awaiting(string $proofId): array
    {
        $browser = $this->signIns->current();
        $proof = $browser instanceof SignInSession ? $this->proofs->awaiting($proofId, $browser) : null;

        return $proof === null ? [null, null] : [$proof, $this->accounts->ofProof($proof)];
    }
}
