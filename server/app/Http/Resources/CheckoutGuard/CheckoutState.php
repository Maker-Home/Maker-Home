<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Http\Resources\Challenges\Challenge;
use App\Support\CheckoutGuard\CheckoutCondition;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * How public checkout stands now (SEC-12, SEC-15), with the challenge a caller who is nobody
 * answers before a checkout while a challenge plugin is on.
 */
#[Example(['state' => 'open', 'pausedAt' => null, 'pauseCause' => null])]
final readonly class CheckoutState
{
    /**
     * @param  CheckoutGuardState  $state  Open or paused.
     * @param  ?Challenge  $challenge  The challenge to show, while checkout is open and a challenge plugin
     *                                 is on, to a caller who is nobody; null otherwise, and for a caller who
     *                                 is somebody, a person signed in, a personal token or a key calling for
     *                                 itself, who is never asked one.
     * @param  ?\DateTimeInterface  $pausedAt  When the pause that holds began; null when none holds.
     * @param  ?CheckoutGuardPauseCause  $pauseCause  What made the pause that holds; null when none holds.
     */
    public function __construct(
        public CheckoutGuardState $state,
        #[Derived] public ?Challenge $challenge,
        public ?\DateTimeInterface $pausedAt,
        public ?CheckoutGuardPauseCause $pauseCause,
    ) {}

    /**
     * How checkout stands: the state, the pause that holds where one does, and the challenge given.
     *
     * @param  CheckoutCondition  $condition  How checkout stands now.
     * @param  ?Challenge  $challenge  The challenge to show this caller; null for none.
     */
    public static function of(CheckoutCondition $condition, ?Challenge $challenge = null): self
    {
        return new self($condition->state, $challenge, $condition->pause?->paused_at, $condition->pause?->cause);
    }
}
