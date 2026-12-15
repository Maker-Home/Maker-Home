<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\Support\Refusal;

/**
 * The guard in front of every payment a person starts (docs/design.md SEC-12, SEC-15): whether a checkout
 * may start and be completed, and the note of how each one ended, which is what it judges by. It may be asked inside a
 * transaction: what it counts is kept so that a rolled-back call still counts, once.
 *
 * Until the checkout guard part binds its own, the default answers that checkout is paused and notes
 * nothing, so a server on which the guard was never bound takes no payment unguarded.
 */
interface CheckoutGuard
{
    /**
     * Whether a checkout may start; one that may is counted as started, against its own sources.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it, as the attempts are counted.
     * @param  ?string  $challengeAnswer  The answer to a challenge the caller was given, as sent; null for
     *                                    none.
     * @return true|Refusal True to start. Refused with `overLimit` where one of the attempt's own sources
     *                      (its address, the email typed, its link, or the signed-in payer) has reached
     *                      the number for one source in the window, which refuses that source alone and
     *                      a signed-in payer too; `challengeNeeded` where a caller who is nobody must
     *                      answer the challenge first, as while a challenge plugin is on; `checkoutPaused` where public checkout is paused for now. A signed-in
     *                      payer is never asked a challenge or paused, and is refused `unavailable` only
     *                      where the guard cannot read its counts.
     */
    public function checkStart(CheckoutAttempt $attempt, ?string $challengeAnswer): true|Refusal;

    /**
     * Whether a checkout begun may be completed, which is where a card is tried: refused while one of the
     * attempt's own sources has reached the number of declines for one source in the window, so checkouts
     * begun in a row and completed one by one try no more cards than one source may. Nothing is counted.
     *
     * @param  CheckoutAttempt  $attempt  Who started it, as given to {@see self::checkStart()}.
     * @return true|Refusal True to complete. Refused with `overLimit` at that number; with `checkoutPaused`
     *                      for a public attempt, or `unavailable` for a signed-in payer, where the guard
     *                      cannot read its counts.
     */
    public function checkComplete(CheckoutAttempt $attempt): true|Refusal;

    /**
     * Note how a checkout ended, once for the attempt: an outcome noted again under the same id, as a
     * job tried again notes it, counts nothing more.
     *
     * @param  string  $attemptId  The public id that names the attempt once: its charge's, or the
     *                             checkout's own where nothing is charged.
     * @param  CheckoutAttempt  $attempt  Who started it, as given to {@see self::checkStart()}.
     * @param  ?string  $methodFingerprint  The payment company's fingerprint of the payment method used, which
     *                                      names a card without being one; null where the plugin gives
     *                                      none.
     * @param  bool  $paid  Whether it was paid; false for a charge the payment company declined.
     *
     * @throws \InvalidArgumentException When the attempt's id is empty.
     */
    public function recordResult(string $attemptId, CheckoutAttempt $attempt, ?string $methodFingerprint, bool $paid): void;
}
