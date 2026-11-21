<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Support\CheckoutGuard\CheckoutCondition;
use App\Support\Contract\Derived;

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
        #[Derived] public ?CheckoutChallenge $challenge,
        public ?\DateTimeInterface $pausedAt,
        public ?CheckoutGuardPauseCause $pauseCause,
    ) {}

    /**
     * How checkout stands, as a caller who is asked no challenge reads it: while a challenge is asked, that it
     * is, with no challenge and no pause; otherwise the state, with the pause that holds where one does.
     *
     * @param  CheckoutCondition  $condition  How checkout stands now.
     */
    public static function asSomebodyReads(CheckoutCondition $condition): self
    {
        return $condition->state === CheckoutGuardState::Challenged
            ? new self(CheckoutGuardState::Challenged, null, null, null)
            : new self($condition->state, null, $condition->pause?->paused_at, $condition->pause?->cause);
    }
}
