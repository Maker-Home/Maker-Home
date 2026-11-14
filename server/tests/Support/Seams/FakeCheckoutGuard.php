<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A checkout guard a test sets: open until told to ask for a challenge or to pause, and keeping every
 * outcome it is told of.
 */
final class FakeCheckoutGuard implements CheckoutGuard
{
    /** The answer it gives a checkout that has not answered a challenge; null to let it start. */
    private ?RefusalCode $refusing = null;

    /** The challenge answer it accepts once it asks for one. */
    private ?string $acceptedAnswer = null;

    /** @var list<array{source: string, paid: bool}> Each outcome noted, in order. */
    public array $outcomes = [];

    /**
     * Ask for a challenge before any checkout starts, and accept this answer to it.
     *
     * @param  string  $answer  The answer that passes.
     */
    public function askForChallenge(string $answer): void
    {
        $this->refusing = RefusalCode::ChallengeNeeded;
        $this->acceptedAnswer = $answer;
    }

    /**
     * Pause every checkout.
     */
    public function pause(): void
    {
        $this->refusing = RefusalCode::CheckoutPaused;
        $this->acceptedAnswer = null;
    }

    /**
     * Start as set.
     *
     * @param  string  $source  What the attempt is counted against.
     * @param  ?string  $challengeAnswer  The answer to the challenge.
     */
    #[\Override]
    public function mayStart(string $source, ?string $challengeAnswer): true|Refusal
    {
        if ($this->refusing === null) {
            return true;
        }
        if ($this->refusing === RefusalCode::ChallengeNeeded && $challengeAnswer !== null && $challengeAnswer === $this->acceptedAnswer) {
            return true;
        }

        return new Refusal($this->refusing, 'Checkout cannot start now.', 'The fake checkout guard refuses.');
    }

    /**
     * Keep the outcome.
     *
     * @param  string  $source  What the attempt was counted against.
     * @param  bool  $paid  Whether it was paid.
     */
    #[\Override]
    public function noteOutcome(string $source, bool $paid): void
    {
        $this->outcomes[] = ['source' => $source, 'paid' => $paid];
    }
}
