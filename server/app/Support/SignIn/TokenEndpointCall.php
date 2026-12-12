<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SignIn\SignInSessionEnd;
use App\Models\SignIn\SignInSession;
use App\Support\Api\RefusalResponse;

/**
 * What the library's stores of codes and renewal values found during one call to the token address,
 * for the step around that call to act on once the call's transaction has ended (docs/design.md API-14,
 * API-15, R60, SEC-7).
 *
 * The call's transaction is rolled back whenever no token is issued, so what must outlast a refused call
 * is noted here and done after the rollback: the end of a sign-in session whose code or renewal value
 * came back after tokens were issued for it, and the answer to a session over its brake. One per
 * process, held in memory and taken whole by that step.
 */
final class TokenEndpointCall
{
    /** @var list<array{0: SignInSession, 1: SignInSessionEnd}> The sessions to end, and why. */
    private array $ends = [];

    /** The answer to give in place of the library's, when a session was over its brake. */
    private ?RefusalResponse $refusal = null;

    /**
     * Note a session to end once the call's transaction has ended.
     *
     * @param  SignInSession  $session  The session.
     * @param  SignInSessionEnd  $reason  Why.
     */
    public function endAfter(SignInSession $session, SignInSessionEnd $reason): void
    {
        $this->ends[] = [$session, $reason];
    }

    /**
     * Note the answer to give in place of the library's.
     *
     * @param  RefusalResponse  $refusal  The answer: a session over its brake.
     */
    public function respondWith(RefusalResponse $refusal): void
    {
        $this->refusal = $refusal;
    }

    /**
     * Take everything noted, and forget it.
     *
     * @return array{ends: list<array{0: SignInSession, 1: SignInSessionEnd}>, refusal: ?RefusalResponse}
     */
    public function take(): array
    {
        $taken = ['ends' => $this->ends, 'refusal' => $this->refusal];
        $this->ends = [];
        $this->refusal = null;

        return $taken;
    }
}
