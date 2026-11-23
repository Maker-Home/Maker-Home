<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\PointedHardwareRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\Access\AccessCredentialType;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\EventMeeting;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Registrations\CheckIns;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A registration checked in at one meeting of its event (docs/design.md EVT-9, AGR-6): when the person
 * arrived, and when they were checked in, whether they came late or left early, and the type of code
 * scanned to check them in, where one was, and how many of the guests the registration brings came
 * with them, and who made it: a person, or an integration key that called alone, set by the call that made
 * the row or checked it in. A person with something the event asks still to sign has arrived and is not
 * checked in until they sign; such a row is no check-in for attendance, and their signing keeps who made
 * it. One for a registration at a meeting.
 * Written only through {@see CheckIns}.
 *
 * The people who teach its event reach it as they reach the event (PRM-15). It belongs to the person
 * registered, so a caller who may not see that person is answered as for a check-in that does not exist
 * (SEC-10).
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_registration_id
 * @property int $event_meeting_id
 * @property CarbonImmutable $arrived_at When the person was marked as arrived.
 * @property ?CarbonImmutable $checked_in_at When they were checked in; null while it waits to sign.
 * @property bool $late Whether they came late.
 * @property bool $left_early Whether they left before the meeting ended.
 * @property ?AccessCredentialType $credential_type The type of code scanned to check them in; null for a tap on their name.
 * @property int $guests_present How many of the registration's guests came with them, 0 to 8; it starts as every guest the registration brings.
 * @property ?int $checked_in_by_person_id The person who checked them in; null for a key's check-in, and for a row made before who was kept.
 * @property ?int $checked_in_by_integration_key_id The integration key that checked them in, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read EventMeeting $meeting
 * @property-read Registration $registration
 */
#[Table('event_check_ins')]
#[Fillable(['event_registration_id', 'event_meeting_id', 'arrived_at', 'checked_in_at', 'late', 'left_early', 'credential_type', 'guests_present', 'checked_in_by_person_id', 'checked_in_by_integration_key_id'])]
final class EventCheckIn extends Model implements AuditedRecord, PointedHardwareRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['checked_in_by_person_id'];

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'event_registration_id', 'event_meeting_id', 'arrived_at', 'checked_in_at', 'late', 'left_early', 'credential_type', 'guests_present', 'checked_in_by_person_id', 'checked_in_by_integration_key_id', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to: the registration, the meeting, and who checked them in.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'event_registration_id' => AuditReference::toRecord(Registration::class),
            'event_meeting_id' => AuditReference::toRecord(EventMeeting::class),
            'checked_in_by_person_id' => AuditReference::toRecord(Person::class),
            'checked_in_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of a check-in does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
        $this->save();
    }

    /**
     * The person it belongs to: the person its registration is for.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->loadMissing('registration')->registration->person_id;
    }

    /**
     * The event its meeting is of, whose instructors reach it.
     */
    #[\Override]
    public function instructedEventKey(): int
    {
        return $this->loadMissing('meeting')->meeting->event_id;
    }

    /**
     * The meeting it is at.
     *
     * @return BelongsTo<EventMeeting, $this>
     */
    public function meeting(): BelongsTo
    {
        return $this->belongsTo(EventMeeting::class, 'event_meeting_id');
    }

    /**
     * The registration it checks in.
     *
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'event_registration_id');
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
            'arrived_at' => 'immutable_datetime',
            'checked_in_at' => 'immutable_datetime',
            'late' => 'boolean',
            'left_early' => 'boolean',
            'credential_type' => AccessCredentialType::class,
            'guests_present' => 'integer',
            'checked_in_by_person_id' => 'integer',
            'checked_in_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
