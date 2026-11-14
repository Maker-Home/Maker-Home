<?php

declare(strict_types=1);

namespace App\Models\Services;

use App\Contracts\AuditedRecord;
use App\Contracts\Services\UnitOccupancy;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Services\ServiceUnits;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One numbered unit of an extra service, a tote or a shelf (docs/design.md SVC-1, SVC-12): its number,
 * which is its own within the service among the units not retired, compared without regard to case, and
 * where it is. A unit is retired and never removed, so a holding that named it still names it. Whether it
 * is held is {@see UnitOccupancy}'s answer, never a column. Written only through {@see ServiceUnits}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_id
 * @property string $number The number it is known by, as an admin wrote it.
 * @property string $location Where it is.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is in use.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('service_units')]
#[Fillable(['service_id', 'number', 'location', 'retired_at'])]
final class ServiceUnit extends Model implements AuditedRecord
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
            'service_id' => AuditClass::Ordinary,
            'number' => AuditClass::Ordinary,
            'location' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
        return ['service_id' => AuditReference::toRecord(Service::class)];
    }

    /**
     * The number names the unit in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['number'];
    }

    /**
     * Whether it is retired.
     */
    public function isRetired(): bool
    {
        return $this->retired_at !== null;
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
            'service_id' => 'integer',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
