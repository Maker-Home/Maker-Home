<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\InstructedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Sessions\Session;
use App\Services\Registrations\WalkInCodes;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A walk-in code (docs/design.md EVT-40): the code an instructor's press makes, good for one seat of
 * their class until it runs out. It keeps its class, who made it, the fingerprint of its secret and when it
 * runs out; the secret itself is shown once and never kept. Where it stands is worked out each time
 * ({@see WalkInCodes::statusesOf()}), never stored. Written only through {@see WalkInCodes}.
 *
 * It is under its class, whose instructors the relationship `instructor` reaches it through (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $made_by_person_id The instructor whose press made it.
 * @property string $secret_fingerprint The fingerprint of its secret.
 * @property CarbonImmutable $expires_at When it runs out.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('walk_in_codes')]
#[Fillable(['session_id', 'made_by_person_id', 'secret_fingerprint', 'expires_at'])]
final class WalkInCode extends Model implements AuditedRecord, InstructedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['made_by_person_id'];

    /**
     * Each column's audit class: the fingerprint of the secret is a secret.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'session_id' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'secret_fingerprint' => AuditClass::Secret,
            'expires_at' => AuditClass::Ordinary,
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
        return [
            'session_id' => AuditReference::toRecord(Session::class),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The trail names a walk-in code through its session (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_id';
    }

    /**
     * The class it is for, whose instructors reach it.
     */
    #[\Override]
    public function instructedSessionKey(): int
    {
        return $this->session_id;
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
            throw new \LogicException("The column {$column} of a walk-in code does not name the person merged away.");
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
            'made_by_person_id' => 'integer',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
