<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A checkout guard a test sets: open until told to ask for a challenge or to pause, and keeping every
 * attempt and outcome it is told of. A signed-in payer paying their own invoice always starts, as the
 * guard lets them. A test that needs checkout open binds this, since the default is paused.
 */
final class FakeCheckoutGuard implements CheckoutGuard
{
    /** The answer it gives a checkout that has not answered a challenge; null to let it start. */
    private ?RefusalCode $refusing = null;

    /** The challenge answer it accepts once it asks for one. */
    private ?string $acceptedAnswer = null;

    /** @var list<CheckoutAttempt> Each attempt it was asked about, in order. */
    public array $attempts = [];

    /** @var list<array{attempt: CheckoutAttempt, methodFingerprint: ?string, paid: bool}> Each outcome noted, in order. */
    public array $outcomes = [];

    /**
     * Ask for a challenge before any checkout but a signed-in payer's own starts, and accept this answer
     * to it.
     *
     * @param  string  $answer  The answer that passes.
     */
    public function askForChallenge(string $answer): void
    {
        $this->refusing = RefusalCode::ChallengeNeeded;
        $this->acceptedAnswer = $answer;
    }

    /**
     * Pause every checkout but a signed-in payer's own, as the guard does (SEC-12).
     */
    public function pause(): void
    {
        $this->refusing = RefusalCode::CheckoutPaused;
        $this->acceptedAnswer = null;
    }

    /**
     * Start as set, and always for a signed-in payer paying their own invoice, as the guard does.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it.
     * @param  ?string  $challengeAnswer  The answer to the challenge.
     */
    #[\Override]
    public function mayStart(CheckoutAttempt $attempt, ?string $challengeAnswer): true|Refusal
    {
        $this->attempts[] = $attempt;
        if ($this->refusing === null || $attempt->payerPersonId !== null) {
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
     * @param  CheckoutAttempt  $attempt  Who started it.
     * @param  ?string  $methodFingerprint  The method's fingerprint.
     * @param  bool  $paid  Whether it was paid.
     */
    #[\Override]
    public function noteOutcome(CheckoutAttempt $attempt, ?string $methodFingerprint, bool $paid): void
    {
        $this->outcomes[] = ['attempt' => $attempt, 'methodFingerprint' => $methodFingerprint, 'paid' => $paid];
    }
}
