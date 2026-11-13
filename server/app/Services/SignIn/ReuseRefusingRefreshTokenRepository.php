<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Query\Builder;
use Laravel\Passport\Bridge\RefreshTokenRepository;

/**
 * Passport's store of renewal values, with what the library does not do (docs/design.md API-15, D167):
 * an old renewal value presented again ends the whole sign-in session, because it means the value was
 * copied; and a value whose session has ended is refused. The other of the two overrides of Passport's
 * internals.
 *
 * The library rotates: each renewal revokes the old token and the old value and issues new ones. It asks
 * whether a value is revoked once, after checking its client, its end and its seal, and the answer
 * claims the value in the same statement, so of two renewals at once exactly one goes ahead and the
 * other counts as reuse.
 */
final class ReuseRefusingRefreshTokenRepository extends RefreshTokenRepository
{
    /**
     * @param  Dispatcher  $events  Passport's events, as the parent takes them.
     * @param  WorkingStore  $working  Passport's tables of tokens and renewal values.
     * @param  SignInSessions  $sessions  Ends the session and judges it live.
     */
    public function __construct(
        Dispatcher $events,
        private readonly WorkingStore $working,
        private readonly SignInSessions $sessions,
    ) {
        parent::__construct($events);
    }

    /**
     * Whether a renewal value is spent: claimed now if it was not, its session ended if it already was.
     *
     * @param  string  $tokenId  Passport's id of the value, from its sealed payload.
     */
    #[\Override]
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $claimed = $this->working->write(WorkingTable::OauthRefreshTokens, static fn (Builder $renewals): int => $renewals
            ->where('id', $tokenId)->where('revoked', false)->update(['revoked' => true]));
        /** @var ?object{user_id: ?string} $token */
        $token = $this->working->table(WorkingTable::OauthRefreshTokens)
            ->join(WorkingTable::OauthAccessTokens->value, 'oauth_access_tokens.id', '=', 'oauth_refresh_tokens.access_token_id')
            ->where('oauth_refresh_tokens.id', $tokenId)->first(['oauth_access_tokens.user_id']);
        $session = $token?->user_id === null ? null : $this->sessions->find($token->user_id);
        if ($claimed === 0) {
            if ($session !== null) {
                $this->sessions->end($session, SignInSessionEnd::RenewalReused);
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
