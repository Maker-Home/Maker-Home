<?php

declare(strict_types=1);

namespace App\Models\TeachingOffers;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\TeachingOffers\TeachingOfferEnd;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An offer to teach (docs/design.md EVT-18): one of a course's instructors offers to teach the course,
 * which people asked for and has no class coming, with the starts they can teach, or to teach a class of
 * it that is coming with no instructor; with a note, and how it ended, when, by whom and an admin's reason.
 * An offer for a course names the class made of it once it is accepted. Whether it is open is worked out
 * from how it ended, never stored apart. Written only through {@see TeachingOffers}.
 *
 * It belongs to its instructor, whose relationship to a caller the permission function reads (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The instructor who offers.
 * @property int $course_id The course.
 * @property ?int $event_id For an offer for a class, that class; for one for a course, the class made when it was accepted; null until then.
 * @property string $starts For an offer for a course, the starts offered, each in UTC as ISO 8601 with a comma between; empty for an offer for a class.
 * @property ?string $note The instructor's note, as typed; null for none.
 * @property ?CarbonImmutable $ended_at When it ended; null while it is open.
 * @property ?TeachingOfferEnd $ended_as How it ended; null while it is open.
 * @property ?int $ended_by_person_id Who ended it; null while it is open, and for one ended by a key or the system.
 * @property ?int $ended_by_integration_key_id The integration key that ended it, where a key called alone; null otherwise.
 * @property ?string $end_reason Why an admin declined it, as the instructor is told; null for any other.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('teaching_offers')]
#[Fillable(['person_id', 'course_id', 'event_id', 'starts', 'note', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason'])]
final class TeachingOffer extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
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
        foreach (['public_id', 'person_id', 'course_id', 'event_id', 'starts', 'note', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason', 'created_at', 'updated_at'] as $column) {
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
            'course_id' => AuditReference::toRecord(Course::class),
            'event_id' => AuditReference::toRecord(Event::class),
            'ended_by_person_id' => AuditReference::toRecord(Person::class),
            'ended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The person it belongs to: its instructor.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * Whether it is an offer to teach a course, and not a class of it.
     */
    public function forCourse(): bool
    {
        return $this->starts !== '';
    }

    /**
     * The starts offered, in the order offered; empty for an offer for a class.
     *
     * @return list<\DateTimeImmutable>
     */
    public function startList(): array
    {
        return $this->starts === '' ? [] : array_map(static fn (string $start): \DateTimeImmutable => new \DateTimeImmutable($start), explode(',', $this->starts));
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
            throw new \LogicException("The column {$column} of an offer to teach does not name the person merged away.");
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
            'course_id' => 'integer',
            'event_id' => 'integer',
            'ended_at' => 'immutable_datetime',
            'ended_as' => TeachingOfferEnd::class,
            'ended_by_person_id' => 'integer',
            'ended_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
