<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Items\UnitState;
use App\Support\Contract\Example;

/**
 * How many units of an item stand in each state today (SVC-14), as the units board heads each
 * item with them. The six add up to every unit of the item, retired ones included.
 */
#[Example(['paid' => 18, 'overdue' => 2, 'toClear' => 1, 'offered' => 0, 'free' => 3, 'outOfUse' => 0])]
final readonly class ItemUnitsByState
{
    /**
     * @param  int  $paid  Held by a holding that is active.
     * @param  int  $overdue  Held by a holding in grace.
     * @param  int  $toClear  Held by a holding that expired or ended, to be cleared and confirmed empty.
     * @param  int  $offered  Held by nobody and kept for a live offer of the item's waitlist.
     * @param  int  $free  Held by nobody and kept for nobody.
     * @param  int  $outOfUse  Retired.
     */
    public function __construct(
        public int $paid,
        public int $overdue,
        public int $toClear,
        public int $offered,
        public int $free,
        public int $outOfUse,
    ) {}

    /**
     * The counts of an item.
     *
     * @param  array<value-of<UnitState>, int>  $counts  How many stand in each state, by its value.
     */
    public static function of(array $counts): self
    {
        return new self(
            $counts[UnitState::Paid->value] ?? 0,
            $counts[UnitState::Overdue->value] ?? 0,
            $counts[UnitState::ToClear->value] ?? 0,
            $counts[UnitState::Offered->value] ?? 0,
            $counts[UnitState::Free->value] ?? 0,
            $counts[UnitState::OutOfUse->value] ?? 0,
        );
    }
}
