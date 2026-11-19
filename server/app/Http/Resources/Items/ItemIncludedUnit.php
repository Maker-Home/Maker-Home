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
use App\Support\PublicId;

/**
 * A number of units of an item included without charge, as the API gives it (docs/design.md SVC-11,
 * MEM-3): what they are included with, as `type`, with that record in the property the type names, and how
 * many. A plan's units are for the membership on it as a whole, however many people it covers; a role's
 * or a certification's are for each person who holds it.
 */
final readonly class ItemIncludedUnit
{
    /**
     * @param  PublicId  $id  The row's id.
     * @param  IncludedUnitType  $type  What the units are included with; the property it names carries that record.
     * @param  int  $units  How many units, one or more.
     * @param  ?PlanSummary  $plan  The plan that includes them, for the type `plan`; left out for any other type.
     * @param  ?RoleSummary  $role  The role, for the type `role`; left out for any other type.
     * @param  ?CertificationSummary  $certification  The certification, for the type `certification`; left out for any other type.
     */
    public function __construct(
        public PublicId $id,
        public IncludedUnitType $type,
        public int $units,
        #[MayBeLeftOut] public ?PlanSummary $plan = null,
        #[MayBeLeftOut] public ?RoleSummary $role = null,
        #[MayBeLeftOut] public ?CertificationSummary $certification = null,
    ) {}

    /**
     * The answer for a row.
     *
     * @param  IncludedWithRow  $with  The row with the record it is included with.
     */
    public static function of(IncludedWithRow $with): self
    {
        $record = $with->record;

        return new self(
            $with->row->publicId(),
            $with->type,
            $with->row->units,
            $record instanceof Plan ? PlanSummary::of($record) : null,
            $record instanceof Role ? RoleSummary::of($record) : null,
            $record instanceof Certification ? CertificationSummary::of($record) : null,
        );
    }
}
