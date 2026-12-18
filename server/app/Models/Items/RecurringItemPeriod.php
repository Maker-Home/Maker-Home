<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\People\WritesMoments;
use App\Services\Items\RecurringItems;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The days one payment of a holding of an extra item paid for (docs/design.md SVC-3, SVC-4, SVC-11): from
 * its first day to its last, both included, and the line of the ledger that paid for them; or the units
 * included with a plan it was given under, with the membership it was given under; or neither, for a term
 * given without charge or brought by an import. A line and an included unit are never both named. A
 * holding's last paid day is the latest last day of its spans, and it is included where its latest span
 * names an included unit. Only ever added, through {@see RecurringItems}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $recurring_item_id
 * @property string $starts_on The first day paid for, `Y-m-d`.
 * @property string $ends_on The last day paid for, `Y-m-d`.
 * @property ?int $invoice_line_id The line that paid for it; null for a term given without charge, under included units or brought by an import.
 * @property ?int $item_included_unit_id The included units it was given under; null for any other.
 * @property ?int $membership_id The membership it was given under, for a term under a plan's included units; null for any other.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('recurring_item_periods')]
#[Fillable(['recurring_item_id', 'starts_on', 'ends_on', 'invoice_line_id', 'item_included_unit_id', 'membership_id'])]
final class RecurringItemPeriod extends Model implements AuditedRecord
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
            'recurring_item_id' => AuditClass::Ordinary,
            'starts_on' => AuditClass::Ordinary,
            'ends_on' => AuditClass::Ordinary,
            'invoice_line_id' => AuditClass::Ordinary,
            'item_included_unit_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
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
            'recurring_item_id' => AuditReference::toRecord(RecurringItem::class),
            'invoice_line_id' => AuditReference::toRecord(InvoiceLine::class),
            'item_included_unit_id' => AuditReference::toRecord(ItemIncludedUnit::class),
            'membership_id' => AuditReference::toRecord(Membership::class),
        ];
    }

    /**
     * The trail names a period of an extra service held through its extra service held (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'recurring_item_id';
    }

    /**
     * No column names a person.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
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
            'recurring_item_id' => 'integer',
            'invoice_line_id' => 'integer',
            'item_included_unit_id' => 'integer',
            'membership_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
