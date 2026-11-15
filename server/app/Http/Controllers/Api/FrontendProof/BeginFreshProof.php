<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendProof;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\FrontendSignIn\ProofWay;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\FrontendProof\BeginFreshProofRequest;
use App\Http\Resources\FrontendProof\BegunFreshProof;
use App\Services\SignInPages\FreshProofWords;
use App\Services\SignInPages\ProofGiving;
use App\Services\SignInPages\SignInAccounts;
use App\Support\FirstParty\FirstPartyRefusals;
use App\Support\Refusal;
use App\Support\SecondFactorPages\StepOffer;
use App\Support\SignIn\CurrentAccessToken;

/**
 * Begin a fresh proof in a first-party frontend's dialog (docs/design.md SEC-59, SEC-2, API-13, D200): the
 * frontend names the operation and the record, and is answered with what is about to be done, in the
 * server's own words, and the ways the person may confirm it is them.
 *
 * The proof is asked with no address to come back to, on the sign-in session of the token in use, so it
 * is given only through this tag's operations, by the browser the handle names. Asked again for the same
 * operation and records while that proof still waits, it answers the same proof, with a new passkey
 * challenge where a passkey is offered, so a dialog drawn again after a wrong answer keeps its proof.
 *
 * A person who has a second factor is offered only the ways that are one, as the server's step offers
 * them (a passkey only where one belongs to the frontend's address, the challenge kept in the browser's
 * session for its one answer); one who has none is offered their password, where they have one, and an
 * emailed link where a link may give the proof, as the server's own proof page offers them
 * ({@see ProofGiving::waysFor()}). A proof for a change of the person's own password or sign-in address
 * also asks the password in use of a person who has one, and the answer says so; such a proof is not
 * offered a link, which never gives it ({@see ProofGiving::linkProves()}).
 */
final readonly class BeginFreshProof
{
    /**
     * @param  FreshProofs  $proofs  Asks for the proof.
     * @param  FreshProofWords  $words  What it is for.
     * @param  SignInAccounts  $accounts  The person who proves, while they may sign in.
     * @param  SecondFactorStep  $secondFactor  Whether the person proves with a second factor.
     * @param  SecondFactorChecks  $checks  The second-factor ways, and a passkey's challenge.
     * @param  ProofGiving  $giving  The ways of a person who has no second factor, and whether the proof also asks the password in use.
     */
    public function __construct(
        private FreshProofs $proofs,
        private FreshProofWords $words,
        private SignInAccounts $accounts,
        private SecondFactorStep $secondFactor,
        private SecondFactorChecks $checks,
        private ProofGiving $giving,
    ) {}

    /**
     * Begin it.
     *
     * @param  BeginFreshProofRequest  $request  The operation and its path parameters.
     * @return BegunFreshProof|Refusal A refusal with code `noProofAsked` for an operation that asks none,
     *                                 `malformed` naming `pathParameters` when they are not exactly that
     *                                 operation's, and `signInNeeded` for a person who may no longer sign in.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(BeginFreshProofRequest $request): BegunFreshProof|Refusal
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.own is for a person: the permission step refuses a call without a token.');
        $proof = $this->proofs->request($token, $request->operationId(), $request->pathParameters());
        if ($proof instanceof Refusal) {
            return $proof;
        }
        $person = $this->accounts->ofProof($proof);
        if ($person === null) {
            return FirstPartyRefusals::signInNeeded();
        }
        $ways = [];
        $options = null;
        $elsewhere = false;
        if ($this->secondFactor->forProof($proof) !== null) {
            $offer = StepOffer::make($this->checks, $request->session(), ProofGiving::STEP, $person);
            $ways = array_map(static fn (SecondFactorKind $way): ProofWay => ProofWay::from($way->value), $offer->ways);
            $options = $offer->passkeyOptions === null ? null : self::byName($offer->passkeyOptions);
            $elsewhere = $offer->elsewhere;
        } else {
            $ways = array_map(static fn (SignInFactor $way): ProofWay => ProofWay::from($way->value), $this->giving->waysFor($proof));
        }

        return new BegunFreshProof(
            $proof->publicId(),
            $this->words->action($proof),
            $this->words->records($proof),
            $ways,
            $this->giving->asksPasswordInUse($proof),
            $options,
            $elsewhere,
            $proof->expires_at,
        );
    }

    /**
     * The passkey options as an object of named members, as the browser's passkey call takes them.
     *
     * @param  array<array-key, mixed>  $options  The options the challenge made.
     * @return array<string, mixed>
     */
    private static function byName(array $options): array
    {
        $named = [];
        foreach ($options as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }
}
