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
 * A correction of one paid span (MEM-6, MIG-3, MIG-25): the span it corrects, the day that
 * span now ends, earlier than it was recorded, and what recorded the correction. A correction to the day
 * before the span's first day withdraws the span, which then covers no day. A span is never changed
 * once recorded; standing reads it by its latest correction, the one with the highest row key. Recorded
 * only through {@see MembershipService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_period_id
 * @property string $paid_through The span's last paid day now, `Y-m-d`; the day before its first day for a span withdrawn.
 * @property PeriodSource $recorded_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('membership_period_corrections')]
#[Fillable(['membership_period_id', 'paid_through', 'recorded_by'])]
final class MembershipPeriodCorrection extends Model implements AuditedRecord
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
            'membership_period_id' => AuditClass::Ordinary,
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
        return ['membership_period_id' => AuditReference::toRecord(MembershipPeriod::class)];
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
            'membership_period_id' => 'integer',
            'recorded_by' => PeriodSource::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
