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
 * the token address's limit. A renewal asked for and not answered (the token address could not be
 * reached, or did not answer in time) is noted with the sign-in, and for a rest after it no request of
 * the browser asks again while the token still lasts, so a slow token address does not hold each of the
 * person's requests for its whole wait; once the token has ended, the next request asks at once. Once
 * the sign-in has ended during a request, the rest of that request has no token to send and is told so,
 * so nothing is sent as nobody for a person who was signed in. Only a refused renewal ends the sign-in here: the sign-in session has ended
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
    /** How long after a renewal went unanswered no request asks again while the token lasts, in seconds. */
    public const int RENEWAL_REST_SECONDS = 60;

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
     * The token to send, renewed first when it is due, this request has not asked yet and no renewal
     * went unanswered within the rest while the token lasts.
     */
    #[\Override]
    public function current(): string|SignInRefusal|null
    {
        $grant = $this->store->grant();
        if ($grant === null) {
            return $this->store->servedSignedIn() ? SignInRefusal::Refused : null;
        }
        $now = $this->clock->now()->getTimestamp();
        if ($grant->isDueForRenewal($now) && ! $this->store->renewalTriedThisRequest() && ! $this->resting($grant, $now)) {
            $renewed = $this->renew($grant);
            if ($renewed instanceof TokenGrant) {
                return $renewed->accessToken;
            }
            if ($renewed === SignInRefusal::Refused) {
                return SignInRefusal::Refused;
            }
        }

        return $grant->isUsable($now) ? $grant->accessToken : SignInRefusal::Unavailable;
    }

    /**
     * The token held, never renewed, for a call no person asked for: a renewal is use of the sign-in
     * session at the server, and such a call is not (SEC-21).
     */
    #[\Override]
    public function held(): string|SignInRefusal|null
    {
        $grant = $this->store->grant();
        if ($grant === null) {
            return $this->store->servedSignedIn() ? SignInRefusal::Refused : null;
        }

        return $grant->isUsable($this->clock->now()->getTimestamp()) ? $grant->accessToken : SignInRefusal::Unavailable;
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
        $askedAt = $this->clock->now()->getTimestamp();
        $renewed = $this->server->renew($grant->refreshToken);
        if ($renewed instanceof TokenGrant) {
            $this->store->renew($renewed);
        } elseif ($renewed === SignInRefusal::Refused) {
            $this->store->signOut();
        } elseif ($renewed === SignInRefusal::Unavailable) {
            $this->store->noteRenewalUnanswered($askedAt);
        }

        return $renewed;
    }

    /**
     * Whether a renewal went unanswered so lately that asking again would only wait for it again, while
     * the token can still be sent.
     *
     * @param  TokenGrant  $grant  The token held.
     * @param  int  $now  The moment, in seconds since the Unix epoch.
     */
    private function resting(TokenGrant $grant, int $now): bool
    {
        $unansweredAt = $this->store->renewalUnansweredAt();

        return $unansweredAt !== null && $now - $unansweredAt < self::RENEWAL_REST_SECONDS && $grant->isUsable($now);
    }
}
