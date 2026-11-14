<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\FreshProofs;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Controllers\SignIn\FreshProofPage;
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
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SignInPages\SignInPagesAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Psr\Clock\ClockInterface;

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
 */
final readonly class ProofStepPage extends StepPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  SecondFactorPagesStep  $step  Checks the answer and gives the proof.
     * @param  FreshProofs  $proofs  Finds the proof.
     * @param  FreshProofWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  SecondFactorStates  $factors  Whether they have a second factor.
     * @param  SignIns  $signIns  The session the browser is signed in to.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        SecondFactorChecks $checks,
        private SecondFactorPagesStep $step,
        private FreshProofs $proofs,
        private FreshProofWords $words,
        private SignInAccounts $accounts,
        private SecondFactorStates $factors,
        private SignIns $signIns,
        private ClockInterface $clock,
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
            return $this->notGiven($proofId);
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
        if (! is_string($proofId)) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $pressed = $browser === null ? null : SecondPress::recall($form->session(), $this->stepName(), $browser->public_id.'|'.$proofId, $this->now());
        if ($pressed !== null) {
            return $this->onTo($pressed);
        }
        [$proof, $person] = $this->awaiting($proofId);
        if ($proof === null || $person === null || $browser === null) {
            return $this->notGiven($proofId);
        }
        $checked = $this->step->check($browser, $way, $answer, $ceremony);
        if ($checked instanceof Refusal) {
            return $this->wrong(SecondFactorPagesAddresses::PROOF_STEP.$proof->public_id, $checked);
        }
        $given = $this->step->finishProof($proof, $browser, $way->signInFactor());
        if ($given instanceof Refusal) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }
        $address = self::toClient($given, ['state' => $given->state]);
        SecondPress::note($form->session(), $this->stepName(), $browser->public_id.'|'.$proofId, $address, $this->now());

        return $this->onTo($address);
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
     * The answer to a step whose proof the browser cannot give: back to the client with
     * `error=signInNeeded` while the proof still waits on another session than the browser's, so the
     * person signs in again there; otherwise the page that says the link does not work.
     *
     * @param  string  $proofId  The proof's id, from the address.
     */
    private function notGiven(string $proofId): RedirectResponse
    {
        $proof = $this->proofs->waiting($proofId);
        if ($proof === null || $proof->sign_in_session_id === $this->signIns->current()?->id) {
            return $this->onTo(SignInPagesAddresses::LINK_NOT_WORKING);
        }

        return $this->onTo(self::toClient($proof, ['state' => $proof->state, 'error' => FreshProofPage::SIGN_IN_NEEDED]));
    }

    /**
     * The client's address for a proof, with what it is told added to its query.
     *
     * @param  FreshProof  $proof  The proof.
     * @param  array<string, string>  $told  The state, and the error where there is one.
     */
    private static function toClient(FreshProof $proof, array $told): string
    {
        $address = $proof->return_address;

        return $address.(str_contains($address, '?') ? '&' : '?').http_build_query($told);
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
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
