<?php

declare(strict_types=1);

namespace Tests\Support\Stubs;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A checkout guard a test sets: open until told to ask for a challenge, to pause, or to hold every source
 * at its own number, and keeping every attempt and outcome it is told of. A signed-in payer paying their
 * own invoice starts past a challenge or a pause, as the guard lets them, and is held at their own number
 * as anyone is. A test that needs checkout open binds this, since the default is paused.
 */
final class FakeCheckoutGuard implements CheckoutGuard
{
    /** The answer it gives a public checkout that has not answered a challenge; null to let it start. */
    private ?RefusalCode $refusing = null;

    /** The challenge answer it accepts once it asks for one. */
    private ?string $acceptedAnswer = null;

    /** Whether every attempt's own sources are held at their number, a signed-in payer's included. */
    private bool $overLimit = false;

    /** @var list<CheckoutAttempt> Each attempt it was asked about, in order. */
    public array $attempts = [];

    /** @var list<array{attemptId: string, attempt: CheckoutAttempt, methodFingerprint: ?string, paid: bool}> Each outcome noted, in order. */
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
     * Refuse every attempt, a signed-in payer's included, as one whose own source is at its number.
     */
    public function holdOverLimit(): void
    {
        $this->overLimit = true;
    }

    /**
     * Start as set, and past a challenge or a pause for a signed-in payer paying their own invoice, as the
     * guard does.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it.
     * @param  ?string  $challengeAnswer  The answer to the challenge.
     */
    #[\Override]
    public function checkStart(CheckoutAttempt $attempt, ?string $challengeAnswer): true|Refusal
    {
        $this->attempts[] = $attempt;
        if ($this->overLimit) {
            return new Refusal(RefusalCode::OverLimit, 'Too many payments have been tried from here just now.', 'The fake checkout guard holds every source.');
        }
        if ($this->refusing === null || $attempt->payerPersonId !== null) {
            return true;
        }
        if ($this->refusing === RefusalCode::ChallengeNeeded && $challengeAnswer !== null && $challengeAnswer === $this->acceptedAnswer) {
            return true;
        }

        return new Refusal($this->refusing, 'Checkout cannot start now.', 'The fake checkout guard refuses.');
    }

    /**
     * Complete as set: refused while it holds every source.
     *
     * @param  CheckoutAttempt  $attempt  Who started it.
     */
    #[\Override]
    public function checkComplete(CheckoutAttempt $attempt): true|Refusal
    {
        if ($this->overLimit) {
            return new Refusal(RefusalCode::OverLimit, 'Too many payments have been tried from here just now.', 'The fake checkout guard holds every source.');
        }

        return true;
    }

    /**
     * Keep the outcome, each time it is told.
     *
     * @param  string  $attemptId  The id that names the attempt once.
     * @param  CheckoutAttempt  $attempt  Who started it.
     * @param  ?string  $methodFingerprint  The method's fingerprint.
     * @param  bool  $paid  Whether it was paid.
     */
    #[\Override]
    public function recordResult(string $attemptId, CheckoutAttempt $attempt, ?string $methodFingerprint, bool $paid): void
    {
        $this->outcomes[] = ['attemptId' => $attemptId, 'attempt' => $attempt, 'methodFingerprint' => $methodFingerprint, 'paid' => $paid];
    }
}
