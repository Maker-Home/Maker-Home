<?php

declare(strict_types=1);

namespace App\Models\Rooms;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Rooms\Rooms;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A room events are held in (docs/design.md EVT-25): whatever the organization calls a place, by the name
 * an admin typed, and the moment it was retired. It states no capacity and no place access is controlled
 * to. A room is retired and never deleted, since an event names it by its row: a retired room is offered
 * to no new event, and the events that name it go on showing its name. Written only through {@see Rooms}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is in use.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('rooms')]
#[Fillable(['name', 'retired_at'])]
final class Room extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a room is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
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
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
