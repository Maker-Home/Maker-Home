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
 * One area an event books (docs/design.md EVT-25): the area, its place in the order the event names them, and
 * the part of the event it is held for, or the whole event where it names none. An area may be named on one
 * event more than once. An event's rows are written again whole when they change. Written only through
 * {@see EventRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property int $area_id The row key of the area.
 * @property int $position Its place in the order named, from 1.
 * @property ?CarbonImmutable $starts_at The start of the part it is held for, inside the event; null for the whole event.
 * @property ?CarbonImmutable $ends_at The end of that part, later than its start; null for the whole event.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_areas')]
#[Fillable(['event_id', 'area_id', 'position', 'starts_at', 'ends_at'])]
final class EventArea extends Model implements AuditedRecord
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
            'position' => AuditClass::Ordinary,
            'starts_at' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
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
            'position' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
