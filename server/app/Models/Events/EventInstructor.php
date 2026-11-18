<?php

declare(strict_types=1);

namespace App\Models\Events;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Events\EventInstructors;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One person who teaches an event: an instructor of a class, or a host of another event (docs/design.md
 * EVT-11). A person is named once on each, and an event names eight at most. Written only through
 * {@see EventInstructors}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property int $person_id The row key of the person who teaches it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_instructors')]
#[Fillable(['event_id', 'person_id'])]
final class EventInstructor extends Model implements AuditedRecord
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
            'person_id' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the event, and the person who teaches it.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['event_id' => AuditReference::toRecord(Event::class), 'person_id' => AuditReference::toRecord(Person::class)];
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
            'person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
