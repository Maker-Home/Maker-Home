<?php

declare(strict_types=1);

namespace App\Models\TimeEntries;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\EventMeeting;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\TimeEntries\TimeEntries;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * When one instructor really started and stopped one meeting of a class (docs/design.md INS-2, POR-12): the
 * moment they pressed Start class, the moment they pressed End class or the class's attendance was
 * submitted, each null where it was not recorded, and the last correction of them, with its reason, when
 * and by whom. Written through {@see TimeEntries}; the sample set writes its past presses as they would
 * have been made.
 *
 * Its public id is for the audit trail alone: the API names an entry by its meeting and its person.
 *
 * @property int $id
 * @property string $public_id
 * @property int $meeting_id
 * @property int $person_id The instructor.
 * @property ?CarbonImmutable $started_at When they started; null for not recorded.
 * @property ?CarbonImmutable $stopped_at When they stopped; null for not recorded.
 * @property ?string $correction_reason Why the last correction was made; null where none was.
 * @property ?CarbonImmutable $corrected_at When it was made; null where none was.
 * @property ?int $corrected_by_person_id Who made it; null where none was.
 * @property ?int $corrected_by_integration_key_id The integration key that corrected it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_time_entries')]
#[Fillable(['meeting_id', 'person_id', 'started_at', 'stopped_at', 'correction_reason', 'corrected_at', 'corrected_by_person_id', 'corrected_by_integration_key_id'])]
final class EventTimeEntry extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'corrected_by_person_id'];

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'meeting_id', 'person_id', 'started_at', 'stopped_at', 'correction_reason', 'corrected_at', 'corrected_by_person_id', 'corrected_by_integration_key_id', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'meeting_id' => AuditReference::toRecord(EventMeeting::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'corrected_by_person_id' => AuditReference::toRecord(Person::class),
            'corrected_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
            'meeting_id' => 'integer',
            'person_id' => 'integer',
            'started_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
            'corrected_at' => 'immutable_datetime',
            'corrected_by_person_id' => 'integer',
            'corrected_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
