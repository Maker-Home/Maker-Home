<?php

declare(strict_types=1);

namespace App\Models\Events;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Events\EventRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One area whose readers a registration for an event opens (docs/design.md EVT-34, D285). An area is
 * named once on each. Written only through {@see EventRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property int $area_id The row key of the area.
 * @property ?int $unlock_seconds How long its door stays unlocked by itself, in seconds from the opening of the window before each meeting (EVT-39); null keeps it locked.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_access_areas')]
#[Fillable(['event_id', 'area_id', 'unlock_seconds'])]
final class EventAccessArea extends Model implements AuditedRecord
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
            'event_id' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'unlock_seconds' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the event, and the area it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['event_id' => AuditReference::toRecord(Event::class), 'area_id' => AuditReference::toRecord(Area::class)];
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
            'event_id' => 'integer',
            'area_id' => 'integer',
            'unlock_seconds' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
