<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Items\IncludedUnitType;
use App\Http\Resources\Memberships\PlanSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Items\IncludedWith as IncludedWithRow;

/**
 * What a holding, or a take, is included with, as the API gives it (docs/design.md SVC-11): the `type` of
 * the item's included units it is given under, with that record in the property the type names, as a row
 * of an item's included units names it.
 */
final readonly class IncludedWith
{
    /**
     * @param  IncludedUnitType  $type  What it is included with; the property it names carries that record.
     * @param  ?PlanSummary  $plan  The plan, for the type `plan`; left out for any other type.
     */
    public function __construct(
        public IncludedUnitType $type,
        #[MayBeLeftOut] public ?PlanSummary $plan = null,
    ) {}

    /**
     * The answer for a row of included units.
     *
     * @param  IncludedWithRow  $with  The row with the record it is included with.
     */
    public static function of(IncludedWithRow $with): self
    {
        return new self($with->type, PlanSummary::of($with->plan));
    }
}
