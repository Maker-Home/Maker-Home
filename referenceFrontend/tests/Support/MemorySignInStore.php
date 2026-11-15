<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\SignInStore;
use App\Support\SignIn\TokenGrant;

/**
 * A sign-in store in memory, which counts how often a person was signed in and out, since each gives a
 * real browser a new session id.
 */
final class MemorySignInStore implements SignInStore
{
    /** How many times {@see signIn()} was called. */
    public int $signIns = 0;

    /** How many times {@see signOut()} was called. */
    public int $signOuts = 0;

    /** How many times a renewal was kept. */
    public int $renewals = 0;

    /** The path kept to go on to once a second factor is set up; null for none. */
    public ?string $afterSetUp = null;

    /** Whether a token was held at any moment, as a request's would be. */
    private bool $held = false;

    /** Whether this request has asked for a renewal. */
    private bool $renewalTried = false;

    /** When a renewal was last asked for and not answered, kept across requests as the session keeps it. */
    private ?int $renewalUnansweredAt = null;

    /** The digest of the handle last answered as not signed in; null for none. */
    public ?string $handleNotSignedIn = null;

    /**
     * @param  ?TokenGrant  $grant  The token held from the start; null for nobody signed in.
     * @param  ?string  $returnTo  The path kept to go to once signed in; null for none.
     */
    public function __construct(
        private ?TokenGrant $grant = null,
        public ?string $returnTo = null,
    ) {}

    /**
     * Keep the path to go to once signed in.
     *
     * @param  string  $path  The path.
     */
    #[\Override]
    public function keepReturnTo(string $path): void
    {
        $this->returnTo = $path;
    }

    /**
     * Take the path to go to once signed in.
     */
    #[\Override]
    public function takeReturnTo(): ?string
    {
        $path = $this->returnTo;
        $this->returnTo = null;

        return $path;
    }

    /**
     * Keep the path to go on to once a second factor is set up.
     *
     * @param  string  $path  The path.
     */
    #[\Override]
    public function keepAfterSetUp(string $path): void
    {
        $this->afterSetUp = $path;
    }

    /**
     * Note that the server answered a handle as not signed in.
     *
     * @param  string  $handleDigest  The handle's digest.
     */
    #[\Override]
    public function noteHandleNotSignedIn(string $handleDigest): void
    {
        $this->handleNotSignedIn = $handleDigest;
    }

    /**
     * The digest of the handle last answered as not signed in.
     */
    #[\Override]
    public function handleNotSignedIn(): ?string
    {
        return $this->handleNotSignedIn;
    }

    /**
     * Sign the person in.
     *
     * @param  TokenGrant  $grant  The token.
     */
    #[\Override]
    public function signIn(TokenGrant $grant): void
    {
        $this->signIns++;
        $this->grant = $grant;
        $this->held = true;
        $this->renewalUnansweredAt = null;
        $this->handleNotSignedIn = null;
    }

    /**
     * Replace the token.
     *
     * @param  TokenGrant  $grant  The new token.
     */
    #[\Override]
    public function renew(TokenGrant $grant): void
    {
        $this->renewals++;
        $this->grant = $grant;
        $this->held = true;
        $this->renewalUnansweredAt = null;
    }

    /**
     * Note that a renewal was asked for and not answered.
     *
     * @param  int  $at  The moment, in seconds since the Unix epoch.
     */
    #[\Override]
    public function noteRenewalUnanswered(int $at): void
    {
        $this->renewalUnansweredAt = $at;
    }

    /**
     * When a renewal was last asked for and not answered.
     */
    #[\Override]
    public function renewalUnansweredAt(): ?int
    {
        return $this->renewalUnansweredAt;
    }

    /**
     * Whether this request has asked for a renewal.
     */
    #[\Override]
    public function renewalTriedThisRequest(): bool
    {
        return $this->renewalTried;
    }

    /**
     * Note that this request has asked for a renewal.
     */
    #[\Override]
    public function noteRenewalTried(): void
    {
        $this->renewalTried = true;
    }

    /**
     * Begin another request through the same browser: what lasts only for a request is forgotten.
     */
    public function nextRequest(): void
    {
        $this->renewalTried = false;
        $this->held = false;
    }

    /**
     * The token held.
     */
    #[\Override]
    public function grant(): ?TokenGrant
    {
        $this->held = $this->held || $this->grant !== null;

        return $this->grant;
    }

    /**
     * Forget everything.
     */
    #[\Override]
    public function signOut(): void
    {
        $this->signOuts++;
        $this->grant = null;
        $this->returnTo = null;
        $this->afterSetUp = null;
        $this->renewalUnansweredAt = null;
        $this->handleNotSignedIn = null;
    }

    /**
     * Whether a token is held now or was held before.
     */
    #[\Override]
    public function servedSignedIn(): bool
    {
        return $this->grant() !== null || $this->held;
    }
}
