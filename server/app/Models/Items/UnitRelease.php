<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Items\RecurringItems;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's confirming that a unit of an extra item was found empty once its holding ended or
 * expired (docs/design.md SVC-8, SVC-12, SVC-15): the unit, the holding that held it, who confirmed it and when,
 * and the line they wrote of what was found in it.
 * From then on the unit is free and the holding has ended. A holding's unit is released once at most.
 * Only ever added, through {@see RecurringItems}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $item_unit_id
 * @property int $recurring_item_id
 * @property ?int $confirmed_by_person_id The admin who confirmed it; null for the system.
 * @property ?int $confirmed_by_integration_key_id The integration key that confirmed it, where a key called alone; null otherwise.
 * @property CarbonImmutable $confirmed_at
 * @property ?string $note What was found in the unit and what became of it, as whoever confirmed it wrote it (SVC-15); null where there was nothing to say.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('unit_releases')]
#[Fillable(['item_unit_id', 'recurring_item_id', 'confirmed_by_person_id', 'confirmed_by_integration_key_id', 'confirmed_at', 'note'])]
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
            'item_unit_id' => AuditClass::Ordinary,
            'recurring_item_id' => AuditClass::Ordinary,
            'confirmed_by_person_id' => AuditClass::Ordinary,
            'confirmed_by_integration_key_id' => AuditClass::Ordinary,
            'confirmed_at' => AuditClass::Ordinary,
            'note' => AuditClass::Ordinary,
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
            'item_unit_id' => AuditReference::toRecord(ItemUnit::class),
            'recurring_item_id' => AuditReference::toRecord(RecurringItem::class),
            'confirmed_by_person_id' => AuditReference::toRecord(Person::class),
            'confirmed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a release of a unit through its extra service held (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'recurring_item_id';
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
            'item_unit_id' => 'integer',
            'recurring_item_id' => 'integer',
            'confirmed_by_person_id' => 'integer',
            'confirmed_by_integration_key_id' => 'integer',
            'confirmed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
