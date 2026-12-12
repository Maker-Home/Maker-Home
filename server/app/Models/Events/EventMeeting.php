<?php

declare(strict_types=1);

namespace App\Models\Events;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\InstructedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Events\EventRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One meeting of an event (docs/design.md EVT-15): its start and its end, moments in UTC, and the areas it
 * is held in as {@see EventMeetingArea} rows. It keeps its row and its id when its time moves. Written only through {@see EventRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at Later than its start.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_meetings')]
#[Fillable(['event_id', 'starts_at', 'ends_at'])]
final class EventMeeting extends Model implements AuditedRecord, InstructedRecord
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
            'event_id' => AuditClass::Ordinary,
            'starts_at' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
        return ['event_id' => AuditReference::toRecord(Event::class)];
    }

    /**
     * The event it is of, whose instructors reach it to take its attendance (EVT-9).
     */
    #[\Override]
    public function instructedEventKey(): int
    {
        return $this->event_id;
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
            'event_id' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
