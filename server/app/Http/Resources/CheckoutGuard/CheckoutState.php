<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Enums\CheckoutGuard\CheckoutGuardState;

/**
 * How public checkout stands now (docs/design.md SEC-12, SEC-15).
 */
final readonly class CheckoutState
{
    /**
     * @param  CheckoutGuardState  $state  Open, asking a challenge first, or paused.
     * @param  ?CheckoutChallenge  $challenge  The challenge to show, while one is asked of the caller; null
     *                                         otherwise, and for a caller who is somebody, a person signed
     *                                         in, a personal token or a key calling for itself, who is
     *                                         never asked one.
     * @param  ?\DateTimeInterface  $pausedAt  When the pause that holds began; null when none holds, as
     *                                         when checkout is paused only because no challenge can be
     *                                         shown.
     * @param  ?CheckoutGuardPauseCause  $pauseCause  What made the pause that holds; null when none holds.
     */
    public function __construct(
        public CheckoutGuardState $state,
        public ?CheckoutChallenge $challenge,
        public ?\DateTimeInterface $pausedAt,
        public ?CheckoutGuardPauseCause $pauseCause,
    ) {}
}
