<?php

declare(strict_types=1);

namespace App\Models\SessionRequests;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\SessionRequests\SessionRequestEnd;
use App\Enums\SessionRequests\TimeOfDay;
use App\Enums\SessionRequests\Weekday;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderAreaLimit;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\SessionRequests\SessionRequests;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A session request (docs/design.md EVT-17): a person's ask for a program to be scheduled, or a suggestion of
 * a class that does not exist yet, with the days and times that suit them, and how it ended, when, by
 * whom, with an admin's reason and the class whose publishing ended it. Whether it is open is worked out
 * from how it ended, never stored apart. Written only through {@see SessionRequests}.
 *
 * It belongs to its person, whose relationship to a caller the permission function reads (PRM-15). A
 * suggestion may name the area it belongs to, and is then under that area for a holding limited to an area
 * (PRM-5): the area's stewards reach it. One that names no area is under no limit.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property ?int $program_id The program asked for; null for a suggestion not yet put under one.
 * @property ?string $suggested_name The name of a class suggested, as the person typed it; null for an ask for a program.
 * @property ?string $suggested_description What the class suggested would teach, as the person typed it; null exactly where the name is.
 * @property ?int $area_id The area a suggestion names, whose stewards are told of it; null for none, and for an ask for a program.
 * @property string $weekdays The days that suit, each a {@see Weekday} with a comma between; empty for any.
 * @property string $times_of_day The times that suit, each a {@see TimeOfDay} with a comma between; empty for any.
 * @property ?CarbonImmutable $ended_at When it ended; null while it is open.
 * @property ?SessionRequestEnd $ended_as How it ended; null while it is open.
 * @property ?int $ended_by_person_id Who ended it; null while it is open, or for one the system or an integration key ended.
 * @property ?int $ended_by_integration_key_id The integration key that ended it, where a key called alone; null otherwise.
 * @property ?string $end_reason Why an admin closed it, as the person is told; null for any other.
 * @property ?int $session_id The class whose publishing ended it; null for any other.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Area $area
 */
#[Table('session_requests')]
#[Fillable(['person_id', 'program_id', 'suggested_name', 'suggested_description', 'weekdays', 'times_of_day', 'ended_at', 'ended_as', 'ended_by_person_id', 'end_reason', 'session_id', 'ended_by_integration_key_id', 'area_id'])]
final class SessionRequest extends Model implements AuditedRecord, LimitedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use UnderAreaLimit;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'ended_by_person_id'];

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'person_id', 'program_id', 'suggested_name', 'suggested_description', 'weekdays', 'times_of_day', 'ended_at', 'ended_as', 'ended_by_person_id', 'end_reason', 'session_id', 'ended_by_integration_key_id', 'area_id', 'created_at', 'updated_at'] as $column) {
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
            'person_id' => AuditReference::toOwner(Person::class),
            'program_id' => AuditReference::toRecord(Program::class),
            'ended_by_person_id' => AuditReference::toRecord(Person::class),
            'session_id' => AuditReference::toRecord(Session::class),
            'ended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'area_id' => AuditReference::toRecord(Area::class),
        ];
    }

    /**
     * The area a suggestion names; null for none.
     */
    #[\Override]
    public function limitArea(): ?Area
    {
        return $this->area_id === null ? null : $this->area;
    }

    /**
     * The area a suggestion names.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /**
     * The person it belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * The days that suit, in the order of the week; empty for any.
     *
     * @return list<Weekday>
     */
    public function weekdayList(): array
    {
        return $this->weekdays === '' ? [] : array_map(static fn (string $day): Weekday => Weekday::from($day), explode(',', $this->weekdays));
    }

    /**
     * The times that suit, in the order of the day; empty for any.
     *
     * @return list<TimeOfDay>
     */
    public function timeOfDayList(): array
    {
        return $this->times_of_day === '' ? [] : array_map(static fn (string $time): TimeOfDay => TimeOfDay::from($time), explode(',', $this->times_of_day));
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
            throw new \LogicException("The column {$column} of a session request does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
        $this->save();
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
            'person_id' => 'integer',
            'program_id' => 'integer',
            'ended_at' => 'immutable_datetime',
            'ended_as' => SessionRequestEnd::class,
            'ended_by_person_id' => 'integer',
            'session_id' => 'integer',
            'ended_by_integration_key_id' => 'integer',
            'area_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
