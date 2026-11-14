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
 * A token due for renewal is renewed before it is used, and the new token and renewal value replace
 * the old. A refused renewal means the sign-in session has ended, or the renewal value was used twice
 * and the server ended it, so the sign-in ends here as well. A renewal that cannot be made now, because
 * the server cannot be reached or its limit holds the call back, ends nothing: the token is still used while it lasts, and after that the
 * call goes without one, and the next request tries again.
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
     * The token to send, renewed first when it is due.
     */
    #[\Override]
    public function current(): ?string
    {
        $grant = $this->store->grant();
        if ($grant === null) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        if (! $grant->isDueForRenewal($now)) {
            return $grant->accessToken;
        }
        $renewed = $this->server->renew($grant->refreshToken);
        if ($renewed instanceof TokenGrant) {
            $this->store->renew($renewed);

            return $renewed->accessToken;
        }
        if ($renewed === SignInRefusal::Refused) {
            $this->store->signOut();

            return null;
        }

        return $now < $grant->expiresAt ? $grant->accessToken : null;
    }

    /**
     * The API no longer takes the token: end the sign-in here.
     */
    #[\Override]
    public function refused(): void
    {
        $this->store->signOut();
    }
}
