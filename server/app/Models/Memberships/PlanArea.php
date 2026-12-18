<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Memberships\PlanAccessLimits;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An area a plan grants (docs/design.md MEM-3, ACC-16): the area, and with it every area inside it and every
 * tool in them. A plan with none grants every area. An area granted and retired later stays granted. A change
 * is a change of a record, in the audit trail. Written only through {@see PlanAccessLimits}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plan_id The row key of the plan.
 * @property int $area_id The row key of the area.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('plan_areas')]
#[Fillable(['plan_id', 'area_id'])]
final class PlanArea extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plan_id' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['plan_id' => AuditReference::toRecord(Plan::class), 'area_id' => AuditReference::toRecord(Area::class)];
    }

    /**
     * The trail names an area a plan gives through its plan (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'plan_id';
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'area_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
