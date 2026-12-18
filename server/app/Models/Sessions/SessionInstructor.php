<?php

declare(strict_types=1);

namespace App\Models\Sessions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Sessions\SessionInstructors;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One person who teaches an event: an instructor of a class, or a host of another event (docs/design.md
 * EVT-11). A person is named once on each, and a session names eight at most. Written only through
 * {@see SessionInstructors}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $person_id The row key of the person who teaches it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_instructors')]
#[Fillable(['session_id', 'person_id'])]
final class SessionInstructor extends Model implements AuditedRecord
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
            'session_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the session, and the person who teaches it.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['session_id' => AuditReference::toRecord(Session::class), 'person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names the row through its session (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_id';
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
            'person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
