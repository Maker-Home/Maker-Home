<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Items\IncludedUnitType;
use App\Http\Resources\Memberships\PlanSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Items\IncludedWith as IncludedWithRow;
use App\Support\PublicId;

/**
 * A number of units of an item included without charge, as the API gives it (docs/design.md SVC-11,
 * MEM-3): what they are included with, as `type`, with that record in the property the type names, and how
 * many. A plan's units are for the membership on it as a whole, however many people it covers.
 */
final readonly class ItemIncludedUnit
{
    /**
     * @param  PublicId  $id  The row's id.
     * @param  IncludedUnitType  $type  What the units are included with; the property it names carries that record.
     * @param  int  $units  How many units, one or more.
     * @param  ?PlanSummary  $plan  The plan that includes them, for the type `plan`; left out for any other type.
     */
    public function __construct(
        public PublicId $id,
        public IncludedUnitType $type,
        public int $units,
        #[MayBeLeftOut] public ?PlanSummary $plan = null,
    ) {}

    /**
     * The answer for a row.
     *
     * @param  IncludedWithRow  $with  The row with the record it is included with.
     */
    public static function of(IncludedWithRow $with): self
    {
        return new self($with->row->publicId(), $with->type, $with->row->units, PlanSummary::of($with->plan));
    }
}
