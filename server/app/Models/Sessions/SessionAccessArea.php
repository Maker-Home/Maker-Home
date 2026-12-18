<?php

declare(strict_types=1);

namespace App\Models\Sessions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Sessions\SessionRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One area whose readers a registration for a session opens (docs/design.md EVT-34, D285). An area is
 * named once on each. Written only through {@see SessionRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $area_id The row key of the area.
 * @property ?int $unlock_seconds How long its door stays unlocked by itself, in seconds from the opening of the window before the session (EVT-39); null keeps it locked.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_access_areas')]
#[Fillable(['session_id', 'area_id', 'unlock_seconds'])]
final class SessionAccessArea extends Model implements AuditedRecord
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
            'area_id' => AuditClass::Ordinary,
            'unlock_seconds' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the session, and the area it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['session_id' => AuditReference::toRecord(Session::class), 'area_id' => AuditReference::toRecord(Area::class)];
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
            'area_id' => 'integer',
            'unlock_seconds' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
