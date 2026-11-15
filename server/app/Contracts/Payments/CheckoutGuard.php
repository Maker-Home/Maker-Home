<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\Support\Refusal;

/**
 * The guard in front of every public payment form (docs/design.md SEC-12, SEC-15): whether a checkout may
 * start, and the note of how each one ended, which is what it judges by. It may be asked inside a
 * transaction: what it counts is kept so that a rolled-back call still counts.
 *
 * Until the checkout guard part binds its own, the default answers that checkout is paused and notes
 * nothing, so a server on which the guard was never bound takes no payment unguarded.
 */
interface CheckoutGuard
{
    /**
     * Whether a checkout may start.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it, as the attempts are counted.
     * @param  ?string  $challengeAnswer  The answer to a challenge the caller was given, as sent; null for
     *                                    none.
     * @return true|Refusal True to start. Refused with `challengeNeeded` where a challenge must be answered
     *                      first, and `checkoutPaused` where checkout is paused for now.
     */
    public function mayStart(CheckoutAttempt $attempt, ?string $challengeAnswer): true|Refusal;

    /**
     * Note how a checkout ended.
     *
     * @param  CheckoutAttempt  $attempt  Who started it, as given to {@see self::mayStart()}.
     * @param  ?string  $methodFingerprint  The payment company's fingerprint of the payment method used, which
     *                                      names a card without being one; null where the plugin gives
     *                                      none.
     * @param  bool  $paid  Whether it was paid; false for a charge the payment company declined.
     */
    public function noteOutcome(CheckoutAttempt $attempt, ?string $methodFingerprint, bool $paid): void;
}
