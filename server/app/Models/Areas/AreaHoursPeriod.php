<?php

declare(strict_types=1);

namespace App\Models\Areas;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SessionRequests\Weekday;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Areas\AreaHours;
use App\Support\Audit\AuditReference;
use App\Support\Hours\WeeklyPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One period of an area's weekly hours (docs/design.md ACC-16): a day, and the minute it opens and the
 * minute it closes, in wall-clock time in the organization's time zone. The hours hold for everything
 * inside the area, and an area with none is open at every hour. A change is a change of a record, in the
 * audit trail. Written only through {@see AreaHours}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $area_id The row key of the area.
 * @property Weekday $day_of_week
 * @property int $opens_minute The minute of the day it opens, 0 to 1439.
 * @property int $closes_minute The minute of the day it closes, 1 to 1440.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('area_hours')]
#[Fillable(['area_id', 'day_of_week', 'opens_minute', 'closes_minute'])]
final class AreaHoursPeriod extends Model implements AuditedRecord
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
            'area_id' => AuditClass::Ordinary,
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
        return ['area_id' => AuditReference::toRecord(Area::class)];
    }

    /**
     * The trail names a period of open hours through its area (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'area_id';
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
            'area_id' => 'integer',
            'day_of_week' => Weekday::class,
            'opens_minute' => 'integer',
            'closes_minute' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
