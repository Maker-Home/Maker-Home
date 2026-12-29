<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Memberships\PeriodSource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Memberships\MembershipService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One paid span of a membership (MEM-6): the day it starts, the last day it pays for,
 * and what recorded it. A span with no last day is one without charge that has no end (MEM-11). Spans
 * are only ever added and never changed: one that ends earlier than recorded is given a
 * {@see MembershipPeriodCorrection}, and is read by its latest one; one whose latest correction ends it the
 * day before its first day is withdrawn and covers no day. Standing on any day is worked out from all of
 * them that stand. Recorded only through {@see MembershipService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id
 * @property string $starts_on `Y-m-d`
 * @property ?string $paid_through The last day paid for, `Y-m-d`; null for no end.
 * @property PeriodSource $recorded_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('membership_periods')]
#[Fillable(['membership_id', 'starts_on', 'paid_through', 'recorded_by'])]
final class MembershipPeriod extends Model implements AuditedRecord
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
            'membership_id' => AuditClass::Ordinary,
            'starts_on' => AuditClass::Ordinary,
            'paid_through' => AuditClass::Ordinary,
            'recorded_by' => AuditClass::Ordinary,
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
        return ['membership_id' => AuditReference::toRecord(Membership::class)];
    }

    /**
     * The trail names a paid period through its membership (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'membership_id';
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
            'membership_id' => 'integer',
            'recorded_by' => PeriodSource::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
