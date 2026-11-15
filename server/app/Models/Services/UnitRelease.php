<?php

declare(strict_types=1);

namespace App\Models\Services;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Services\ServiceHoldings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's confirming that a unit of an extra service was found empty once its holding ended or
 * expired (docs/design.md SVC-8, SVC-12): the unit, the holding that held it, who confirmed it and when.
 * From then on the unit is free and the holding has ended. A holding's unit is released once at most.
 * Only ever added, through {@see ServiceHoldings}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_unit_id
 * @property int $service_holding_id
 * @property ?int $confirmed_by_person_id The admin who confirmed it; null for the system.
 * @property CarbonImmutable $confirmed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('unit_releases')]
#[Fillable(['service_unit_id', 'service_holding_id', 'confirmed_by_person_id', 'confirmed_at'])]
final class UnitRelease extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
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
            'service_unit_id' => AuditClass::Ordinary,
            'service_holding_id' => AuditClass::Ordinary,
            'confirmed_by_person_id' => AuditClass::Ordinary,
            'confirmed_at' => AuditClass::Ordinary,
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
        return [
            'service_unit_id' => AuditReference::toRecord(ServiceUnit::class),
            'service_holding_id' => AuditReference::toRecord(ServiceHolding::class),
            'confirmed_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The admin who confirmed it is the one column that names a person.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['confirmed_by_person_id'];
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
            'service_unit_id' => 'integer',
            'service_holding_id' => 'integer',
            'confirmed_by_person_id' => 'integer',
            'confirmed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
