<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Memberships\PlanService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A grace period a plan had before the one it has now, with the day it began to apply (docs/design.md
 * MEM-3, MEM-17): it held from that day until the next one began. The plan holds the grace that
 * applies now and the day it began; each change of the grace keeps the one it replaces here, so
 * standing for a past day reads the grace that held on it. Only ever added, through {@see PlanService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plan_id
 * @property int $grace_period_seconds
 * @property string $applies_from The day it began to apply, `Y-m-d`.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('plan_grace_periods')]
#[Fillable(['plan_id', 'grace_period_seconds', 'applies_from'])]
final class PlanGracePeriod extends Model implements AuditedRecord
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
            'grace_period_seconds' => AuditClass::Ordinary,
            'applies_from' => AuditClass::Ordinary,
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
        return ['plan_id' => AuditReference::toRecord(Plan::class)];
    }

    /**
     * The trail names a grace period of a plan through its plan (AUD-7).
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
            'grace_period_seconds' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
