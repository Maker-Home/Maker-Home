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
     *                                 tables cannot be read, or while a closing is due and not yet
     *                                 recorded, both of which count as paused.
     * @param  ?int  $closingDeclines  Where a challenge is asked and none can be had and no pause is
     *                                 recorded yet, the declines of every public form together since the
     *                                 last resume, which the guard records a closing for; null otherwise.
     */
    public function __construct(
        public CheckoutGuardState $state,
        public ?CheckoutPause $pause = null,
        public ?int $closingDeclines = null,
    ) {}
}
