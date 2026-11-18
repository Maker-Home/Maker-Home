<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\EventMeeting;
use App\Models\People\WritesMoments;
use App\Services\Registrations\CheckIns;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A registration marked a no-show at one meeting of its event by whoever takes its attendance
 * (docs/design.md EVT-9): one for a registration at a meeting, and never beside a check-in at that
 * meeting, which clears it. The mark changes nothing of whether the person attended. Written only through
 * {@see CheckIns}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_registration_id
 * @property int $event_meeting_id
 * @property CarbonImmutable $created_at When it was marked.
 * @property CarbonImmutable $updated_at
 */
#[Table('event_no_shows')]
#[Fillable(['event_registration_id', 'event_meeting_id'])]
final class EventNoShow extends Model implements AuditedRecord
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
        $classes = [];
        foreach (['public_id', 'event_registration_id', 'event_meeting_id', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to: the registration, and the meeting.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'event_registration_id' => AuditReference::toRecord(Registration::class),
            'event_meeting_id' => AuditReference::toRecord(EventMeeting::class),
        ];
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
            'event_registration_id' => 'integer',
            'event_meeting_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
