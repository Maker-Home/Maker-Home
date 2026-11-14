<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\AccessTokens;
use App\Contracts\AuthorizationServer;
use App\Contracts\SignInStore;
use App\Enums\SignInRefusal;
use App\Support\SignIn\TokenGrant;
use Psr\Clock\ClockInterface;

/**
 * The signed-in person's token, kept current (docs/design.md API-15, SEC-21).
 *
 * A token due for renewal (from half its life) is renewed before it is used, and the new token and
 * renewal value replace the old. A request asks the token address once at most, whatever it calls, so a
 * renewal that cannot be made now is not asked again by every call of the request and does not spend
 * the token address's limit. Only a refused renewal ends the sign-in here: the sign-in session has ended
 * on the server, or the renewal value was used twice and the server ended it. A renewal that cannot be
 * made now, because the server cannot be reached, its limit holds the call back or it refused the
 * frontend's own credentials, ends nothing: the token is still sent while it lasts, and after its end the
 * call is answered as unavailable without being made, until a later request renews it.
 *
 * When the API does not take a token ({@see notTaken()}) a renewal is asked for, at once: a token the
 * server has ended gets a refused renewal, which ends the sign-in, and a clock that differs from the
 * server's gets a new token; the frontend's own key refused gets a renewal refused for the client, which
 * keeps the sign-in.
 */
final readonly class SignedInSession implements AccessTokens
{
    /**
     * @param  SignInStore  $store  Where the token is kept.
     * @param  AuthorizationServer  $server  Where it is renewed.
     * @param  ClockInterface  $clock  When it is due.
     */
    public function __construct(
        private SignInStore $store,
        private AuthorizationServer $server,
        private ClockInterface $clock,
    ) {}

    /**
     * Whether a person is signed in through this browser.
     */
    public function isSignedIn(): bool
    {
        return $this->store->grant() !== null;
    }

    /**
     * The token to send, renewed first when it is due and this request has not asked yet.
     */
    #[\Override]
    public function current(): string|SignInRefusal|null
    {
        $grant = $this->store->grant();
        if ($grant === null) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        if ($grant->isDueForRenewal($now) && ! $this->store->renewalTriedThisRequest()) {
            $renewed = $this->renew($grant);
            if ($renewed instanceof TokenGrant) {
                return $renewed->accessToken;
            }
            if ($renewed === SignInRefusal::Refused) {
                return null;
            }
        }

        return $grant->isUsable($now) ? $grant->accessToken : SignInRefusal::Unavailable;
    }

    /**
     * The API did not take the token: renew it now, unless this request has asked already.
     */
    #[\Override]
    public function notTaken(): string|SignInRefusal
    {
        $grant = $this->store->grant();
        if ($grant === null) {
            return SignInRefusal::Refused;
        }
        if ($this->store->renewalTriedThisRequest()) {
            return SignInRefusal::Unavailable;
        }
        $renewed = $this->renew($grant);

        return $renewed instanceof TokenGrant ? $renewed->accessToken : $renewed;
    }

    /**
     * The person's own sign-in session was ended through this browser: end the sign-in here.
     */
    #[\Override]
    public function refused(): void
    {
        $this->store->signOut();
    }

    /**
     * Ask the token address for a renewal, once for the request: keep what it gives, and end the sign-in
     * when it refuses the renewal value.
     *
     * @param  TokenGrant  $grant  The token held.
     */
    private function renew(TokenGrant $grant): TokenGrant|SignInRefusal
    {
        $this->store->noteRenewalTried();
        $renewed = $this->server->renew($grant->refreshToken);
        if ($renewed instanceof TokenGrant) {
            $this->store->renew($renewed);
        } elseif ($renewed === SignInRefusal::Refused) {
            $this->store->signOut();
        }

        return $renewed;
    }
}
