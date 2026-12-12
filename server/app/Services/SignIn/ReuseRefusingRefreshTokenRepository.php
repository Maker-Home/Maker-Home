<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\WorkingTable;
use App\Http\Middleware\SignIn\IssueInOneTransaction;
use App\Services\Audit\WorkingStore;
use App\Support\SignIn\TokenEndpointCall;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Query\Builder;
use Laravel\Passport\Bridge\RefreshTokenRepository;

/**
 * Passport's store of renewal values, with what the library does not do (docs/design.md API-15, R60,
 * D167): an old renewal value presented again after tokens were issued for it ends the whole sign-in
 * session, because it means the value was copied; a value whose session has ended is refused; and a
 * session renewing faster than its brake is refused. The other of the two overrides of Passport's
 * internals.
 *
 * The library rotates: each renewal revokes the old token and the old value and issues new ones. It asks
 * whether a value is revoked once, after checking its client, its end and its seal, and the answer
 * claims the value in the same statement, inside the one transaction the token address runs in
 * ({@see IssueInOneTransaction}): the claim commits with the new tokens, and
 * any refusal or fault after it rolls it back. Of two renewals at once, the second waits on the first
 * one's claim and counts as reuse only when the first committed; that end is left to the step around the
 * call, which writes it after the call's own rollback. A value revoked with its token, not used, has no
 * row left ({@see SignInSessionService::revokeToken()}), so presenting it is refused and ends nothing.
 */
final class ReuseRefusingRefreshTokenRepository extends RefreshTokenRepository
{
    /**
     * @param  Dispatcher  $events  Passport's events, as the parent takes them.
     * @param  WorkingStore  $working  Passport's tables of tokens and renewal values.
     * @param  SignInSessionRepository  $sessions  Judges a session live, and stamps its use.
     * @param  TokenEndpointCall  $call  Where a session to end, or an answer to give, is noted.
     * @param  TokenEndpointLimiter  $limits  The session's brake.
     */
    public function __construct(
        Dispatcher $events,
        private readonly WorkingStore $working,
        private readonly SignInSessionRepository $sessions,
        private readonly TokenEndpointCall $call,
        private readonly TokenEndpointLimiter $limits,
    ) {
        parent::__construct($events);
    }

    /**
     * Whether a renewal value is spent: claimed now if it was not, its session noted to end if it already
     * was.
     *
     * @param  string  $tokenId  Passport's id of the value, from its sealed payload.
     */
    #[\Override]
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        /** @var ?object{user_id: ?string} $token */
        $token = $this->working->table(WorkingTable::OauthRefreshTokens)
            ->join(WorkingTable::OauthAccessTokens->value, 'oauth_access_tokens.id', '=', 'oauth_refresh_tokens.access_token_id')
            ->where('oauth_refresh_tokens.id', $tokenId)->first(['oauth_access_tokens.user_id']);
        $session = $token?->user_id === null ? null : $this->sessions->find($token->user_id);
        $overBrake = $session === null ? null : $this->limits->limitSession($session);
        if ($overBrake !== null) {
            $this->call->respondWith($overBrake);

            return true;
        }
        $claimed = $this->working->write(WorkingTable::OauthRefreshTokens, static fn (Builder $renewals): int => $renewals
            ->where('id', $tokenId)->where('revoked', false)->update(['revoked' => true]));
        if ($claimed === 0) {
            if ($session !== null) {
                $this->call->endAfter($session, SignInSessionEnd::RenewalReused);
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
