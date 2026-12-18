<?php

declare(strict_types=1);

namespace App\Models\SessionChangeRequests;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\InstructedRecord;
use App\Enums\AuditClass;
use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Sessions\Session;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A request to move or cancel a class (docs/design.md EVT-11): an instructor's ask of a class they teach,
 * what is asked for a move, why, where it stands, and who decided it and when, with an admin's words where
 * it was declined. Written only through {@see SessionChangeRequests}.
 *
 * It is under its class, whose instructors the relationship `instructor` reaches it through (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $requested_by_person_id
 * @property SessionChangeRequestType $type
 * @property ?CarbonImmutable $starts_at For a move, the start asked; null for a cancel.
 * @property ?CarbonImmutable $ends_at For a move, the end asked, later than its start, worked out when it was asked where none was sent; null for a cancel.
 * @property ?list<array{areaId: string, startsAt: ?string, endsAt: ?string}> $areas For a move, the areas it would book, by their public ids, each with its part; null for a cancel.
 * @property ?string $reason Why; null only for one made at once that gave none.
 * @property SessionChangeRequestState $state
 * @property ?int $decided_by_person_id Who decided it; null while it is pending, where the system withdrew it, or for one made at once while nobody was signed up for the class.
 * @property ?int $decided_by_integration_key_id The integration key that decided it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $decided_at When it was decided; null while it is pending.
 * @property ?string $decline_reason An admin's words, for one declined; null for any other.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_change_requests')]
#[Fillable(['session_id', 'requested_by_person_id', 'type', 'starts_at', 'ends_at', 'areas', 'reason', 'state', 'decided_by_person_id', 'decided_by_integration_key_id', 'decided_at', 'decline_reason'])]
final class SessionChangeRequest extends Model implements AuditedRecord, InstructedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['requested_by_person_id', 'decided_by_person_id'];

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'session_id', 'requested_by_person_id', 'type', 'starts_at', 'ends_at', 'areas', 'reason', 'state', 'decided_by_person_id', 'decided_by_integration_key_id', 'decided_at', 'decline_reason'] as $column) {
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
            'session_id' => AuditReference::toRecord(Session::class),
            'requested_by_person_id' => AuditReference::toRecord(Person::class),
            'decided_by_person_id' => AuditReference::toRecord(Person::class),
            'decided_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a request to change a session through its session (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_id';
    }

    /**
     * The class it is about, whose instructors reach it.
     */
    #[\Override]
    public function instructedSessionKey(): int
    {
        return $this->session_id;
    }

    /**
     * Whether it was made at once, decided by no admin: an instructor's own move or cancel of a class
     * nobody was signed up for. Worked out from its state and its decider, and never stored: one approved
     * with nobody who decided it.
     */
    public function automatic(): bool
    {
        return $this->state === SessionChangeRequestState::Approved && $this->decided_by_person_id === null && $this->decided_by_integration_key_id === null;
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
            throw new \LogicException("The column {$column} of a request to change a class does not name the person merged away.");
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
            'session_id' => 'integer',
            'requested_by_person_id' => 'integer',
            'type' => SessionChangeRequestType::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'areas' => 'array',
            'state' => SessionChangeRequestState::class,
            'decided_by_person_id' => 'integer',
            'decided_by_integration_key_id' => 'integer',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
