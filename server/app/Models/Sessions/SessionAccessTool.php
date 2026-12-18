<?php

declare(strict_types=1);

namespace App\Models\Sessions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Tools\Tool;
use App\Services\Sessions\SessionRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One tool that a registration for a session opens, with whether it waits for an instructor
 * (docs/design.md EVT-34). A tool is named once on each. Written only through {@see SessionRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $tool_id The row key of the tool.
 * @property bool $instructor_first Whether the tool opens only once an instructor has badged on to it or has checked the person in.
 * @property ?int $unlock_seconds How long the tool stays switched on for anyone, in seconds from the opening of the window before the session (EVT-39); null keeps it locked.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_access_tools')]
#[Fillable(['session_id', 'tool_id', 'instructor_first', 'unlock_seconds'])]
final class SessionAccessTool extends Model implements AuditedRecord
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
            'tool_id' => AuditClass::Ordinary,
            'instructor_first' => AuditClass::Ordinary,
            'unlock_seconds' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the session, and the tool it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['session_id' => AuditReference::toRecord(Session::class), 'tool_id' => AuditReference::toRecord(Tool::class)];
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
            'tool_id' => 'integer',
            'instructor_first' => 'boolean',
            'unlock_seconds' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
