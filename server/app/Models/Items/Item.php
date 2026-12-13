<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Items\ItemTakenBy;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Items\Items;
use App\Services\Pricing\TaxTable;
use App\Support\Memberships\GracePeriods;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An item of the Store (docs/design.md D307, POR-20, SVC-1, SVC-3, PAY-18, PAY-67): its name and
 * description, who may take it, its grace past a paid term, the tax class its lines are set apart in where
 * it differs from the class of its type of line, whether it is offered, whether the Store shows it, whether it hands out numbered units
 * and whether it is a donation, both fixed when it is made. Each price it is offered at is a
 * {@see ItemPrice}, paid once or recurring; each unit is a {@see ItemUnit}. A numbered item is no donation.
 * An item's name is data, never code. Made and changed only through {@see Items}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property ?string $description What it is, in the organization's words; null for none.
 * @property bool $donation Whether it is a donation, so each of its lines is of the type `donation`; never changes.
 * @property bool $numbered Whether it hands out numbered units, so that it is limited to them.
 * @property ItemTakenBy $taken_by
 * @property int $grace_period_seconds How long past the last paid day a holding of it is in grace.
 * @property int $clear_days How many days the holder of a unit has to clear it once the holding ends or expires (SVC-15).
 * @property ?string $tax_class_key The key of the tax class its lines are set apart in; null for the class
 *                                  of its type of line. Set only by the tax table ({@see TaxTable::setApart()}).
 * @property ?string $tax_class_advised_by On whose advice its lines were set apart in their class, which a
 *                                         taxed class requires (PAY-72); null where nobody's was given.
 * @property bool $offered Whether it may be taken now.
 * @property bool $shown_in_store Whether the Store shows it (SVC-13): one not shown is on no page of the
 *                                Store, and is found only where a course or a general event lists it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('items')]
#[Fillable(['name', 'description', 'donation', 'numbered', 'taken_by', 'grace_period_seconds', 'clear_days', 'offered', 'shown_in_store'])]
final class Item extends Model implements AuditedRecord, Referable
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
            'name' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'donation' => AuditClass::Ordinary,
            'numbered' => AuditClass::Ordinary,
            'taken_by' => AuditClass::Ordinary,
            'grace_period_seconds' => AuditClass::Ordinary,
            'clear_days' => AuditClass::Ordinary,
            'tax_class_key' => AuditClass::Ordinary,
            'tax_class_advised_by' => AuditClass::Ordinary,
            'offered' => AuditClass::Ordinary,
            'shown_in_store' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The name names the item in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['name'];
    }

    /**
     * The grace in whole days, a part of a day counting as a day, as a plan's is counted.
     */
    public function graceDays(): int
    {
        return GracePeriods::daysOf($this->grace_period_seconds);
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
            'donation' => 'boolean',
            'numbered' => 'boolean',
            'taken_by' => ItemTakenBy::class,
            'grace_period_seconds' => 'integer',
            'clear_days' => 'integer',
            'offered' => 'boolean',
            'shown_in_store' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it: its name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
