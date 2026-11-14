<?php

declare(strict_types=1);

namespace App\Support\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Models\CheckoutGuard\CheckoutPause;

/**
 * How public checkout stands at one moment, as the counts and the pauses give it (docs/design.md SEC-12):
 * open, asking a challenge, or paused, with the pause that holds.
 */
final readonly class CheckoutCondition
{
    /**
     * @param  CheckoutGuardState  $state  How it stands.
     * @param  ?CheckoutPause  $pause  The pause that holds; null when none does, as while the guard's
     *                                 tables cannot be read, which counts as paused.
     */
    public function __construct(
        public CheckoutGuardState $state,
        public ?CheckoutPause $pause = null,
    ) {}
}
