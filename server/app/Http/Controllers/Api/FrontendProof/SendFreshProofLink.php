<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendProof;

use App\Contracts\People\SignInAddresses;
use App\Services\SignInPages\ProofGiving;
use App\Services\SignInPages\SignInLinkLimits;
use App\Support\Api\RefusalResponse;
use App\Support\FrontendProof\AskedProof;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use Illuminate\Http\Request;

/**
 * Send a new emailed link that gives a fresh proof, for a person who has no second factor
 * (docs/design.md SEC-59, SEC-20, SEC-63): it goes to their sign-in address and lands on the frontend
 * that asked, at its page for a proof's link, to be opened in the same browser.
 *
 * It is counted as the server's page counts it: by the browser's sign-in session, which only the
 * person's signed-in browser can spend, and by the day's number for their own address, never by the
 * address alone. A person who has a second factor is sent nothing, since a link never proves them. The
 * link is made, committed and then sent outside any transaction, so the operation keeps its own.
 */
final readonly class SendFreshProofLink
{
    /**
     * @param  ProofGiving  $giving  Sends the link.
     * @param  SignInLinkLimits  $limits  The counts of a link to the person's own address.
     * @param  SignInAddresses  $addresses  The person's sign-in address.
     */
    public function __construct(
        private ProofGiving $giving,
        private SignInLinkLimits $limits,
        private SignInAddresses $addresses,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The call, with the browser's session.
     * @param  AskedProof  $freshProofId  The proof the path named, which the caller's session asked for.
     * @return RefusalResponse|Refusal|null Null once it is sent; otherwise `overLimit` with the seconds to
     *                                      wait, `secondFactorNeeded` for a person who has a second factor,
     *                                      `linkNotWorking` for a proof that also asks the password in use,
     *                                      which a link never gives, `signInNeeded` for a proof that waits on another sign-in
     *                                      session, and `notFound` for one that no longer waits.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(Request $request, AskedProof $freshProofId): RefusalResponse|Refusal|null
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.own is for a person: the permission step refuses a call without a token.');
        $counted = $this->limits->byOwnSession($request, $token->session, $this->addresses->of($token->session->signedInPerson())?->value);
        if ($counted !== null) {
            return $counted;
        }
        $sent = $this->giving->sendLink($request, $freshProofId->proof->public_id);

        return $sent->answer instanceof Refusal ? $sent->answer : null;
    }
}
