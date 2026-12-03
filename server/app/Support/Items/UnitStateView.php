<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\UnitState;

/**
 * Where one numbered unit of an extra item stands today (docs/design.md SVC-14, SVC-15), as the one decider
 * works it out: its state, the day it is to be cleared by where it is to be cleared, and the holding that
 * holds it, read whole, where one does.
 */
final readonly class UnitStateView
{
    /**
     * @param  UnitState  $state  Where it stands.
     * @param  ?string  $clearBy  The day it is to be cleared by, `Y-m-d`; null unless it is to be cleared.
     * @param  ?RecurringItemView  $holding  The holding that holds it; null where none does.
     */
    public function __construct(
        public UnitState $state,
        public ?string $clearBy,
        public ?RecurringItemView $holding,
    ) {}
}
