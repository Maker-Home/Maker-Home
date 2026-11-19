<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\AccessTokens;
use App\Enums\SignInRefusal;

/**
 * A token a test chooses, with what a renewal after the API did not take it answers, which records how
 * often the API did not take it and whether the sign-in was ended here.
 */
final class FakeAccessTokens implements AccessTokens
{
    /** Whether {@see refused()} was called. */
    public bool $wasRefused = false;

    /** How many times {@see notTaken()} was called. */
    public int $notTaken = 0;

    /** How many times {@see current()} was called. */
    public int $current = 0;

    /** How many times {@see held()} was called. */
    public int $held = 0;

    /**
     * @param  string|SignInRefusal|null  $token  The token to send; Unavailable for one that cannot be
     *                                            sent now; Refused for a sign-in that ended in this
     *                                            request; null for nobody signed in.
     * @param  string|SignInRefusal  $renewal  What a renewal after the API did not take the token
     *                                         answers: a new token, or the token address's refusal.
     */
    public function __construct(
        private string|SignInRefusal|null $token = null,
        private string|SignInRefusal $renewal = SignInRefusal::Unavailable,
    ) {}

    /**
     * The token chosen.
     */
    #[\Override]
    public function current(): string|SignInRefusal|null
    {
        $this->current++;

        return $this->token;
    }

    /**
     * The token chosen, as it is, recording that it was asked for so: a held token is never renewed.
     */
    #[\Override]
    public function held(): string|SignInRefusal|null
    {
        $this->held++;

        return $this->token;
    }

    /**
     * The renewal chosen: a new token replaces the old, and a refusal of the renewal value ends the
     * sign-in for the rest of the request.
     */
    #[\Override]
    public function notTaken(): string|SignInRefusal
    {
        $this->notTaken++;
        if (is_string($this->renewal)) {
            $this->token = $this->renewal;
        } elseif ($this->renewal === SignInRefusal::Refused) {
            $this->wasRefused = true;
            $this->token = SignInRefusal::Refused;
        }

        return $this->renewal;
    }

    /**
     * Record that the sign-in was ended here: the rest of the request has no token to send.
     */
    #[\Override]
    public function refused(): void
    {
        $this->wasRefused = true;
        $this->token = SignInRefusal::Refused;
    }
}
