<?php

declare(strict_types=1);

namespace App\Support\Stubs;

use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\Stubs\StubBinding;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The checkout guard until the checkout guard part binds its own (docs/design.md SEC-12): checkout is
 * paused, and nothing is noted. A guard's default refuses, so a server on which the real guard was never
 * bound, or was bound under another contract, takes no payment through an unguarded form.
 */
final readonly class PausedCheckoutGuard implements CheckoutGuard, StubBinding
{
    /**
     * Refuse it: checkout is not open on this server yet.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it, unread.
     * @param  ?string  $challengeAnswer  The answer to a challenge, unread.
     */
    #[\Override]
    public function checkStart(CheckoutAttempt $attempt, ?string $challengeAnswer): Refusal
    {
        return new Refusal(
            RefusalCode::CheckoutPaused,
            'Payments cannot be accepted here just now.',
            'Checkout is not open on this server yet: no checkout guard is bound (SEC-12).',
        );
    }

    /**
     * Refuse it: checkout is not open on this server yet.
     *
     * @param  CheckoutAttempt  $attempt  Who started it, unread.
     */
    #[\Override]
    public function checkComplete(CheckoutAttempt $attempt): Refusal
    {
        return $this->checkStart($attempt, null);
    }

    /**
     * Note nothing.
     *
     * @param  string  $attemptId  The id that names the attempt once.
     * @param  CheckoutAttempt  $attempt  Who started it.
     * @param  ?string  $methodFingerprint  The method's fingerprint.
     * @param  bool  $paid  Whether it was paid.
     */
    #[\Override]
    public function recordResult(string $attemptId, CheckoutAttempt $attempt, ?string $methodFingerprint, bool $paid): void {}
}
