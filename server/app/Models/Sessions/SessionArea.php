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
 * One area a session books (docs/design.md EVT-25): the area, its place in the order the session names them, and
 * the part of the session it is held for, or the whole session where it names none. An area may be named on one
 * session more than once. A session's rows are written again whole when they change. Written only through
 * {@see SessionRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property int $area_id The row key of the area.
 * @property int $position Its place in the order named, from 1.
 * @property ?CarbonImmutable $starts_at The start of the part it is held for, inside the session; null for the whole session.
 * @property ?CarbonImmutable $ends_at The end of that part, later than its start; null for the whole session.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_areas')]
#[Fillable(['session_id', 'area_id', 'position', 'starts_at', 'ends_at'])]
final class SessionArea extends Model implements AuditedRecord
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
            'position' => AuditClass::Ordinary,
            'starts_at' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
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
            'position' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
