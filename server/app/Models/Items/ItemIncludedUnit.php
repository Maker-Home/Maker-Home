<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Memberships\Plan;
use App\Models\People\WritesMoments;
use App\Services\Items\Items;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A number of units of an item that a plan includes without charge (docs/design.md SVC-11, MEM-3): data on
 * the item, as a price is. A plan's number is for the membership as a whole, however many people it
 * covers. One offered row at most for an item and a plan, and one unit or more. A row taken off that a
 * holding's term names is kept, as no longer offered, so the term still names the plan it was given
 * under; it gives no room. Whether a person has room under it,
 * and which holdings were given a term under it, are worked out and never kept here (P6). Written only
 * through {@see Items}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $item_id
 * @property int $plan_id The plan that includes the units.
 * @property int $units How many units, one or more.
 * @property bool $offered Whether it gives room now; false for a row taken off that a term still names.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('item_included_units')]
#[Fillable(['item_id', 'plan_id', 'units', 'offered'])]
final class ItemIncludedUnit extends Model implements AuditedRecord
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
            'item_id' => AuditClass::Ordinary,
            'plan_id' => AuditClass::Ordinary,
            'units' => AuditClass::Ordinary,
            'offered' => AuditClass::Ordinary,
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
            'item_id' => AuditReference::toRecord(Item::class),
            'plan_id' => AuditReference::toRecord(Plan::class),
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
            'item_id' => 'integer',
            'plan_id' => 'integer',
            'units' => 'integer',
            'offered' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
