<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Items\IncludedUnitType;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Memberships\Plan;
use App\Models\People\WritesMoments;
use App\Models\Permissions\Role;
use App\Services\Items\Items;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A number of units of an item that a plan, a role or a certification includes without charge
 * (docs/design.md SVC-11, MEM-3): data on the item, as a price is, naming exactly one of the three. A
 * plan's number is for the membership as a whole, however many people it covers; a role's or a
 * certification's is for each person who holds it. One offered row at most for an item and a plan, a role
 * or a certification, and one unit or more. A row taken off that a holding's term names is kept, as no
 * longer offered, so the term still names what it was given under; it gives no room. Whether a person has
 * room under it,
 * and which holdings were given a term under it, are worked out and never kept here (P6). Written only
 * through {@see Items}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $item_id
 * @property ?int $plan_id The plan that includes the units; null for a row of a role or a certification.
 * @property ?int $role_id The role that includes them; null for any other row, and while the migration that adds it is pending.
 * @property ?int $certification_id The certification that includes them; null for any other row, and while the migration that adds it is pending.
 * @property int $units How many units, one or more.
 * @property bool $offered Whether it gives room now; false for a row taken off that a term still names.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('item_included_units')]
#[Fillable(['item_id', 'plan_id', 'role_id', 'certification_id', 'units', 'offered'])]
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
            'role_id' => AuditClass::Ordinary,
            'certification_id' => AuditClass::Ordinary,
            'units' => AuditClass::Ordinary,
            'offered' => AuditClass::Ordinary,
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
            'role_id' => AuditReference::toRecord(Role::class),
            'certification_id' => AuditReference::toRecord(Certification::class),
        ];
    }

    /**
     * The trail names units of an extra service included through its extra service (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'item_id';
    }

    /**
     * What the units are included with: the type of the one record the row names. A row read before the
     * migration that adds a role and a certification names a plan.
     */
    public function type(): IncludedUnitType
    {
        $attributes = $this->getAttributes();

        return match (true) {
            ($attributes['role_id'] ?? null) !== null => IncludedUnitType::Role,
            ($attributes['certification_id'] ?? null) !== null => IncludedUnitType::Certification,
            default => IncludedUnitType::Plan,
        };
    }

    /**
     * The row key of the record the row names: its plan's, its role's or its certification's.
     *
     * @throws \LogicException When the row names none, which its check never lets it.
     */
    public function recordKey(): int
    {
        $attributes = $this->getAttributes();
        $key = $attributes[match ($this->type()) {
            IncludedUnitType::Plan => 'plan_id',
            IncludedUnitType::Role => 'role_id',
            IncludedUnitType::Certification => 'certification_id',
        }] ?? null;
        if ($key === null) {
            throw new \LogicException('A row of included units names a plan, a role or a certification.');
        }

        return (int) $key;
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
            'role_id' => 'integer',
            'certification_id' => 'integer',
            'units' => 'integer',
            'offered' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
