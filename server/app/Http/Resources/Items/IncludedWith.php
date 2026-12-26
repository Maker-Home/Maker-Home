<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Items\IncludedUnitType;
use App\Http\Resources\Reference;
use App\Models\Certifications\Certification;
use App\Models\Memberships\Plan;
use App\Models\Permissions\Role;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\Items\IncludedWith as IncludedWithRow;

/**
 * What a holding, or a take, is included with, as the API gives it (SVC-11): the `type` of
 * the item's included units it is given under, with that record in the property the type names, as a row
 * of an item's included units names it.
 */
#[Example(['type' => 'plan'])]
final readonly class IncludedWith
{
    /**
     * @param  IncludedUnitType  $type  What it is included with; the property it names carries that record.
     * @param  ?Reference  $plan  The plan, for the type `plan`; left out for any other type.
     * @param  ?Reference  $role  The role, for the type `role`; left out for any other type.
     * @param  ?Reference  $certification  The certification, for the type `certification`; left out for any other type.
     */
    public function __construct(
        public IncludedUnitType $type,
        #[MayBeLeftOut] #[References('plan')] public ?Reference $plan = null,
        #[MayBeLeftOut] #[References('role')] public ?Reference $role = null,
        #[MayBeLeftOut] #[References('certification')] public ?Reference $certification = null,
    ) {}

    /**
     * The answer for a row of included units.
     *
     * @param  IncludedWithRow  $with  The row with the record it is included with.
     */
    public static function of(IncludedWithRow $with): self
    {
        $record = $with->record;

        return new self(
            $with->type,
            $record instanceof Plan ? Reference::of($record) : null,
            $record instanceof Role ? Reference::of($record) : null,
            $record instanceof Certification ? Reference::of($record) : null,
        );
    }
}
