<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendProof;

use App\Http\Resources\FrontendProof\GivenFreshProof;
use App\Services\SignInPages\ProofGiving;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Give a fresh proof by pressing the emailed link this browser opened (docs/design.md SEC-59, SEC-20,
 * R96): the link is used up and the proof given, in one transaction the flow opens, and the browser's
 * session is given a new handle, which the answer carries. A second press within seconds is answered as
 * the first and gives nothing again.
 *
 * A link not opened in this browser, used, run out or whose proof no longer waits is `linkNotWorking`;
 * a proof waiting on a sign-in session this browser is not signed in to is `signInNeeded`; a person who
 * has a second factor is `secondFactorNeeded`, since a link never proves them. Every rule of it is
 * {@see ProofGiving}'s.
 */
final readonly class GiveFreshProofByLink
{
    /**
     * @param  ProofGiving  $giving  Gives the proof with the link.
     */
    public function __construct(private ProofGiving $giving) {}

    /**
     * Press it.
     *
     * @param  Request  $request  The call, with the browser's session.
     * @return GivenFreshProof|Refusal A refusal with code `linkNotWorking`, `signInNeeded` or `secondFactorNeeded`.
     *
     * @throws \LogicException When the flow answers a proof that was not given, which it never does here.
     */
    public function __invoke(Request $request): GivenFreshProof|Refusal
    {
        $given = $this->giving->byLink($request);
        $proof = $given->answer;
        if ($proof instanceof Refusal) {
            return $proof;
        }
        if (! $given->isGiven()) {
            throw new \LogicException('Pressing a proof\'s link answers it given or refused.');
        }

        return new GivenFreshProof($proof->publicId());
    }
}
