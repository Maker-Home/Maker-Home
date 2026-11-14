<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\Support\Refusal;

/**
 * The guard in front of every public payment form (docs/design.md SEC-12, SEC-15): whether a checkout may
 * start, and the note of how each one ended, which is what it judges by. It may be asked inside a
 * transaction: what it counts is kept so that a rolled-back call still counts.
 *
 * Until the checkout guard part binds its own, the default lets every checkout start and notes nothing.
 */
interface CheckoutGuard
{
    /**
     * Whether a checkout may start for a source.
     *
     * @param  string  $source  What the attempt is counted against: the caller's address as the rate limits
     *                          count it.
     * @param  ?string  $challengeAnswer  The answer to a challenge the caller was given, as sent; null for
     *                                    none.
     * @return true|Refusal True to start. Refused with `challengeNeeded` where a challenge must be answered
     *                      first, and `checkoutPaused` where checkout is paused for now.
     */
    public function mayStart(string $source, ?string $challengeAnswer): true|Refusal;

    /**
     * Note how a checkout ended.
     *
     * @param  string  $source  What the attempt was counted against, as given to {@see self::mayStart()}.
     * @param  bool  $paid  Whether it was paid; false for a charge the provider refused.
     */
    public function noteOutcome(string $source, bool $paid): void;
}
