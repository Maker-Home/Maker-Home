<?php

declare(strict_types=1);

namespace App\Models\NoShows;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\NoShows\RegistrationBlockState;
use App\Http\Resources\NoShows\RegistrationBlock as RegistrationBlockResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Registrations\Registration;
use App\Services\NoShows\NoShowLadder;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A block from registering (docs/design.md EVT-21): the person, the no-show that called for it, where it
 * stands, who decided it and when, an admin's words where it was let go, and for one approved how many
 * days it runs, from when and until when, who ended it early and why, and when its end was announced.
 * The ladder makes one pending and withdraws it ({@see NoShowLadder}); an admin's decisions approve,
 * decline and end it ({@see RegistrationBlockDecisions}). It is its person's record, so a path that names it
 * is answered only to a caller who may see that person (SEC-10).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Who it blocks.
 * @property int $registration_id The no-show that called for it.
 * @property RegistrationBlockState $state
 * @property ?int $decided_by_person_id Who decided it; null while it is pending, and where the system withdrew it.
 * @property ?int $decided_by_integration_key_id The integration key that decided it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $decided_at When it was decided or withdrawn; null while it is pending.
 * @property ?string $decline_reason An admin's words, for one declined; null for any other.
 * @property ?int $days How many days it runs, for one approved; null for any other.
 * @property ?CarbonImmutable $starts_at When it starts, for one approved; null for any other.
 * @property ?CarbonImmutable $ends_at When it ends, the moment itself counting as over, for one approved; null for any other.
 * @property ?int $ended_by_person_id Who ended it early; null for one not ended early.
 * @property ?int $ended_by_integration_key_id The integration key that ended it early, where a key called alone; null otherwise.
 * @property ?string $end_reason Why it was ended early; null for one not ended early.
 * @property ?CarbonImmutable $end_announced_at When its end was announced; null while it is not.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('registration_blocks')]
#[Fillable(['person_id', 'registration_id', 'state', 'decided_by_person_id', 'decided_by_integration_key_id', 'decided_at', 'decline_reason', 'days', 'starts_at', 'ends_at', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason', 'end_announced_at'])]
final class RegistrationBlock extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'decided_by_person_id', 'ended_by_person_id'];

    /**
     * Each column's audit class. Why a block was let go or ended may say something personal, so each
     * reason is sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'person_id', 'registration_id', 'state', 'decided_by_person_id', 'decided_by_integration_key_id', 'decided_at', 'days', 'starts_at', 'ends_at', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_announced_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }
        $classes['decline_reason'] = AuditClass::Sensitive;
        $classes['end_reason'] = AuditClass::Sensitive;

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
            'person_id' => AuditReference::toRecord(Person::class),
            'registration_id' => AuditReference::toRecord(Registration::class),
            'decided_by_person_id' => AuditReference::toRecord(Person::class),
            'decided_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'ended_by_person_id' => AuditReference::toRecord(Person::class),
            'ended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a block on registering through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * Why a block was declined or ended early is a field of its person. An answer carries it with the block,
     * and the trail reads what it was under the class of the person's profile, as of a person read whole
     * (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'decline_reason' => [new PersonField(RegistrationBlockResource::class, 'declineReason', readAs: VisibilityClass::Profile)],
                'end_reason' => [new PersonField(RegistrationBlockResource::class, 'endReason', readAs: VisibilityClass::Profile)],
            ],
            'person_id',
        );
    }

    /**
     * The person it blocks.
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
            throw new \LogicException("The column {$column} of a block from registering does not name the person merged away.");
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
            'registration_id' => 'integer',
            'state' => RegistrationBlockState::class,
            'decided_by_person_id' => 'integer',
            'decided_by_integration_key_id' => 'integer',
            'decided_at' => 'immutable_datetime',
            'days' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'ended_by_person_id' => 'integer',
            'ended_by_integration_key_id' => 'integer',
            'end_announced_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
