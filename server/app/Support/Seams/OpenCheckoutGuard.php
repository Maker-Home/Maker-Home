<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Payments\CheckoutGuard;
use App\Support\Refusal;

/**
 * The checkout guard until the checkout guard part binds its own (docs/design.md SEC-12): every checkout
 * may start, and nothing is noted. So a copy of the system without that part still takes payments, as it
 * would with the guard open.
 */
final readonly class OpenCheckoutGuard implements CheckoutGuard
{
    /**
     * Let it start.
     *
     * @param  string  $source  What the attempt is counted against.
     * @param  ?string  $challengeAnswer  The answer to a challenge, unread.
     */
    #[\Override]
    public function mayStart(string $source, ?string $challengeAnswer): true|Refusal
    {
        return true;
    }

    /**
     * Note nothing.
     *
     * @param  string  $source  What the attempt was counted against.
     * @param  bool  $paid  Whether it was paid.
     */
    #[\Override]
    public function noteOutcome(string $source, bool $paid): void {}
}
