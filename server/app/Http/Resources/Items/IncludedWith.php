<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Items\IncludedUnitType;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Memberships\PlanSummary;
use App\Http\Resources\Roles\RoleSummary;
use App\Models\Certifications\Certification;
use App\Models\Memberships\Plan;
use App\Models\Permissions\Role;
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
     * @param  ?RoleSummary  $role  The role, for the type `role`; left out for any other type.
     * @param  ?CertificationSummary  $certification  The certification, for the type `certification`; left out for any other type.
     */
    public function __construct(
        public IncludedUnitType $type,
        #[MayBeLeftOut] public ?PlanSummary $plan = null,
        #[MayBeLeftOut] public ?RoleSummary $role = null,
        #[MayBeLeftOut] public ?CertificationSummary $certification = null,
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
            $record instanceof Plan ? PlanSummary::of($record) : null,
            $record instanceof Role ? RoleSummary::of($record) : null,
            $record instanceof Certification ? CertificationSummary::of($record) : null,
        );
    }
}
