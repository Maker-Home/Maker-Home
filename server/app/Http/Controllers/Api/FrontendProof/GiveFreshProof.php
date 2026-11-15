<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendProof;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Http\Requests\FrontendProof\GiveFreshProofRequest;
use App\Services\SignInPages\ProofGiving;
use App\Services\SignInPages\SecurityProofs;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\WrongPasswords;
use App\Support\Api\RefusalResponse;
use App\Support\FrontendProof\AskedProof;
use App\Support\Refusal;
use App\Support\SecondFactorPages\KeptInBrowser;

/**
 * Give a fresh proof in a first-party frontend's dialog (docs/design.md SEC-59, SEC-2, R97, R128): with
 * the password, for a person who has no second factor, or with a code from an authenticator app, a
 * recovery code or a passkey, for one who has; and with the password in use beside a second factor
 * where beginning the proof said it is asked. The proof then counts for the action it was asked for.
 *
 * Only the browser signed in to the session that asked can give it, while it waits. Each guess is
 * counted before it is checked and stays counted when the call is refused, so the operation keeps its
 * own transactions. A proof given by password gives the browser's session a new handle, which the
 * answer carries; one given with a second factor keeps it, and a second press of the same answer within
 * seconds is answered as the first, checking nothing again. A wrong answer is `malformed` naming
 * `answer`, in the words of the way it came, since the person chose the way and naming it tells nobody
 * anything, or `passwordInUse` for the password in use.
 * Every rule of it is {@see ProofGiving}'s.
 */
final readonly class GiveFreshProof
{
    /**
     * @param  ProofGiving  $giving  Checks the answer and gives the proof.
     * @param  SignInAccounts  $accounts  The person who proves.
     * @param  SecurityProofs  $security  What their password guesses are counted against.
     * @param  WrongPasswords  $wrongPasswords  How long a wait after wrong passwords still runs.
     */
    public function __construct(
        private ProofGiving $giving,
        private SignInAccounts $accounts,
        private SecurityProofs $security,
        private WrongPasswords $wrongPasswords,
    ) {}

    /**
     * Give it.
     *
     * @param  GiveFreshProofRequest  $request  The way, the answer and the password in use.
     * @param  AskedProof  $freshProofId  The proof the path named, which the caller's session asked for.
     * @return RefusalResponse|Refusal|null Null once it is given; otherwise a refusal with code `malformed`
     *                                      for a wrong answer, `overLimit` while guesses are held,
     *                                      `passwordTooShort` for a right password shorter than the
     *                                      account now asks, `secondFactorNeeded` for a password from a
     *                                      person who has a second factor, `signInNeeded` for a proof
     *                                      that waits on another sign-in session, and `notFound` for one
     *                                      that no longer waits.
     *
     * @throws \LogicException When the flow answers a proof that was not given, which it never does here.
     */
    public function __invoke(GiveFreshProofRequest $request, AskedProof $freshProofId): RefusalResponse|Refusal|null
    {
        $proofId = $freshProofId->proof->public_id;
        $factor = $request->secondFactor();
        $outcome = $factor === null
            ? $this->giving->byPassword($request, $proofId, $request->answer())
            : $this->giving->bySecondFactor(
                $request,
                $proofId,
                $factor,
                $request->answer(),
                $factor === SecondFactorKind::PasskeyOrSecurityKey ? KeptInBrowser::takeCeremony($request->session(), ProofGiving::STEP) : null,
                $request->passwordInUse(),
            );
        if ($outcome->isGiven()) {
            return null;
        }
        $refusal = $outcome->answer instanceof Refusal ? $outcome->answer : throw new \LogicException('Giving a proof answers it given or refused.');

        return $this->asSent($request, $freshProofId, $refusal, $outcome->waitSeconds);
    }

    /**
     * The refusal as this operation's input names its fields: a wrong password, code, recovery code or
     * passkey answer under `answer`, the password in use under its own name; and a wait, after wrong
     * passwords or after wrong second-factor answers, with its seconds.
     *
     * @param  GiveFreshProofRequest  $request  The request.
     * @param  AskedProof  $asked  The proof.
     * @param  Refusal  $refusal  The flow's refusal.
     * @param  int  $secondFactorWait  The seconds a wait after wrong second-factor answers still runs, as
     *                                 the flow carried them; nought for any other refusal.
     */
    private function asSent(GiveFreshProofRequest $request, AskedProof $asked, Refusal $refusal, int $secondFactorWait): RefusalResponse|Refusal
    {
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields[$field === ProofGiving::PASSWORD_IN_USE_FIELD ? $field : 'answer'] = $words;
        }
        $named = new Refusal($refusal->code, $refusal->message, $refusal->devMessage, $fields, $refusal->permission);
        if ($secondFactorWait > 0) {
            return new RefusalResponse($named, ['Retry-After' => (string) $secondFactorWait]);
        }
        $person = $refusal->code === RefusalCode::OverLimit && $this->heldPassword($request, $refusal) ? $this->accounts->ofProof($asked->proof) : null;
        if ($person === null) {
            return $named;
        }
        $countedAs = $this->security->countedAs($person);
        $seconds = $this->wrongPasswords->pastCeiling($request, $countedAs) ? 0 : $this->wrongPasswords->secondsLeft($request, $countedAs);

        return $seconds > 0 ? new RefusalResponse($named, ['Retry-After' => (string) $seconds]) : $named;
    }

    /**
     * Whether a refusal of a wait is about a password, the one typed as the way or the password in use,
     * as against a second factor's answers.
     *
     * @param  GiveFreshProofRequest  $request  The request.
     * @param  Refusal  $refusal  The refusal.
     */
    private function heldPassword(GiveFreshProofRequest $request, Refusal $refusal): bool
    {
        return $request->secondFactor() === null || isset($refusal->fields[ProofGiving::PASSWORD_IN_USE_FIELD]);
    }
}
