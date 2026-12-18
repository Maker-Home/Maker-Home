<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SessionRequests\Weekday;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Memberships\PlanAccessLimits;
use App\Support\Audit\AuditReference;
use App\Support\Hours\WeeklyPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One period of a plan's weekly hours (docs/design.md MEM-3, ACC-16): a day, and the minute it opens and the
 * minute it closes, in wall-clock time in the organization's time zone. A plan with none grants every hour.
 * A change is a change of a record, in the audit trail. Written only through {@see PlanAccessLimits}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plan_id The row key of the plan.
 * @property Weekday $day_of_week
 * @property int $opens_minute The minute of the day it opens, 0 to 1439.
 * @property int $closes_minute The minute of the day it closes, 1 to 1440.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('plan_hours')]
#[Fillable(['plan_id', 'day_of_week', 'opens_minute', 'closes_minute'])]
final class PlanHoursPeriod extends Model implements AuditedRecord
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
            'day_of_week' => AuditClass::Ordinary,
            'opens_minute' => AuditClass::Ordinary,
            'closes_minute' => AuditClass::Ordinary,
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
     * The trail names a period of a plan's hours through its plan (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'plan_id';
    }

    /**
     * The period it holds.
     */
    public function period(): WeeklyPeriod
    {
        return new WeeklyPeriod($this->day_of_week, $this->opens_minute, $this->closes_minute);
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
            'day_of_week' => Weekday::class,
            'opens_minute' => 'integer',
            'closes_minute' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
