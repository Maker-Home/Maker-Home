<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\WorkingTable;
use App\Http\Middleware\SignIn\IssueInOneTransaction;
use App\Services\Audit\WorkingStore;
use App\Support\SignIn\TokenEndpointCall;
use Illuminate\Database\Query\Builder;
use Laravel\Passport\Bridge\AuthCodeRepository;

/**
 * Passport's store of one-time codes, with what the library does not do (docs/design.md API-14, R60,
 * D167): a code presented again after tokens were issued for it ends the sign-in session it came from,
 * and every token of it; a code whose session has ended is refused; and a session presenting codes and
 * renewal values faster than its brake is refused. One of the two overrides of Passport's internals.
 *
 * The library asks whether a code is revoked once, after it has checked the client, the code's end and
 * its seal, and before anything is issued. The answer claims the code in the same statement (revoked
 * becomes true only where it was false), inside the one transaction the token address runs in
 * ({@see IssueInOneTransaction}): the claim commits with the tokens issued
 * for it, and any refusal or fault after it rolls it back, so the client can present the code again. Of
 * two exchanges at once, the second waits on the first one's claim; it finds the code unused when the
 * first was rolled back, and spent when the first committed. Only then is the session ended, and that
 * end is left to the step around the call, which writes it after the call's own rollback.
 */
final class ReuseRefusingAuthCodeRepository extends AuthCodeRepository
{
    /**
     * @param  WorkingStore  $working  Passport's table of codes.
     * @param  SignInSessionRepository  $sessions  Judges a session live, and stamps its use.
     * @param  TokenEndpointCall  $call  Where a session to end, or an answer to give, is noted.
     * @param  TokenEndpointLimiter  $limits  The session's brake.
     */
    public function __construct(
        private readonly WorkingStore $working,
        private readonly SignInSessionRepository $sessions,
        private readonly TokenEndpointCall $call,
        private readonly TokenEndpointLimiter $limits,
    ) {}

    /**
     * Whether a code is spent: claimed now if it was not, its session noted to end if it already was.
     *
     * @param  string  $codeId  Passport's id of the code, from its sealed payload.
     */
    #[\Override]
    public function isAuthCodeRevoked(string $codeId): bool
    {
        /** @var ?object{user_id: string} $code */
        $code = $this->working->table(WorkingTable::OauthAuthCodes)->where('id', $codeId)->first(['user_id']);
        if ($code === null) {
            return true;
        }
        $session = $this->sessions->find($code->user_id);
        $overBrake = $session === null ? null : $this->limits->limitSession($session);
        if ($overBrake !== null) {
            $this->call->respondWith($overBrake);

            return true;
        }
        $claimed = $this->working->write(WorkingTable::OauthAuthCodes, static fn (Builder $codes): int => $codes
            ->where('id', $codeId)->where('revoked', false)->update(['revoked' => true]));
        if ($claimed === 0) {
            if ($session !== null) {
                $this->call->endAfter($session, SignInSessionEnd::CodeReused);
            }

            return true;
        }

        if ($session === null || ! $this->sessions->isLive($session)) {
            return true;
        }
        $this->sessions->touch($session);

        return false;
    }
}
