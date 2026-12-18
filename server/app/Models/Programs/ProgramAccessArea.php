<?php

declare(strict_types=1);

namespace App\Models\Programs;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Programs\Programs;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One area that a program names as a usual arrangement (docs/design.md EVT-34, R392): a session of it takes
 * the area, whose readers its registrations open, when the class is made. An area is named once on each.
 * Written only through {@see Programs}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $program_id
 * @property int $area_id The row key of the area.
 * @property ?int $unlock_seconds How long its door stays unlocked by itself, in seconds from the opening of the window before a session starts (EVT-39); null keeps it locked.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('program_access_areas')]
#[Fillable(['program_id', 'area_id', 'unlock_seconds'])]
final class ProgramAccessArea extends Model implements AuditedRecord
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
            'area_id' => AuditClass::Ordinary,
            'unlock_seconds' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the program, and the area it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['program_id' => AuditReference::toRecord(Program::class), 'area_id' => AuditReference::toRecord(Area::class)];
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
            'area_id' => 'integer',
            'unlock_seconds' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
