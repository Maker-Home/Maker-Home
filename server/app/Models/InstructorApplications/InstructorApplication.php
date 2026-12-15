<?php

declare(strict_types=1);

namespace App\Models\InstructorApplications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\InstructorApplications\InstructorApplicationEnd;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Services\InstructorApplications\InstructorApplications;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An instructor application (docs/design.md EVT-41): a person asks to be evaluated to teach a program, with
 * a few words on what they know of it, and how it ended, when, by whom and an admin's reason. Whether it is
 * open is worked out from how it ended, never stored apart. Written only through
 * {@see InstructorApplications}.
 *
 * It belongs to the person who applied, whose relationship to a caller the permission function reads
 * (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person who applied.
 * @property int $program_id The program.
 * @property string $note What they know of the program, as typed.
 * @property ?CarbonImmutable $ended_at When it ended; null while it is open.
 * @property ?InstructorApplicationEnd $ended_as How it ended; null while it is open.
 * @property ?int $ended_by_person_id Who ended it; null while it is open, or for one ended by the system.
 * @property ?int $ended_by_integration_key_id The integration key that ended it, where a key called alone; null otherwise.
 * @property ?string $end_reason Why an admin declined it, as the person is told; null for any other.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('instructor_applications')]
#[Fillable(['person_id', 'program_id', 'note', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason'])]
final class InstructorApplication extends Model implements AuditedRecord, RecordOfPerson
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
        foreach (['public_id', 'person_id', 'program_id', 'note', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason', 'created_at', 'updated_at'] as $column) {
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
            'ended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The person it belongs to: the one who applied.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            throw new \LogicException("The column {$column} of an instructor application does not name the person merged away.");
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
            'ended_as' => InstructorApplicationEnd::class,
            'ended_by_person_id' => 'integer',
            'ended_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
