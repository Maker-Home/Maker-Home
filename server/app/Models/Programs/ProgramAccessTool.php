<?php

declare(strict_types=1);

namespace App\Models\Programs;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Tools\Tool;
use App\Services\Programs\Programs;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One tool that a program names as a usual arrangement (docs/design.md EVT-34, R392): a session of it takes
 * the tool, with whether it waits for an instructor, when the class is made. A tool is named once on each.
 * Written only through {@see Programs}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $program_id
 * @property int $tool_id The row key of the tool.
 * @property bool $instructor_first Whether the tool opens only once an instructor has badged on to it or has checked the person in.
 * @property ?int $unlock_seconds How long the tool stays switched on for anyone, in seconds from the opening of the window before a session starts (EVT-39); null keeps it locked.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('program_access_tools')]
#[Fillable(['program_id', 'tool_id', 'instructor_first', 'unlock_seconds'])]
final class ProgramAccessTool extends Model implements AuditedRecord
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
            'program_id' => AuditClass::Ordinary,
            'tool_id' => AuditClass::Ordinary,
            'instructor_first' => AuditClass::Ordinary,
            'unlock_seconds' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the program, and the tool it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['program_id' => AuditReference::toRecord(Program::class), 'tool_id' => AuditReference::toRecord(Tool::class)];
    }

    /**
     * The trail names the row through its program (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'program_id';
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
            'program_id' => 'integer',
            'tool_id' => 'integer',
            'instructor_first' => 'boolean',
            'unlock_seconds' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
