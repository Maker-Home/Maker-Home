<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\WritesMoments;
use App\Services\Items\RecurringItems;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The days one payment of a holding of an extra item paid for (docs/design.md SVC-3, SVC-4): from its
 * first day to its last, both included, and the line of the ledger that paid for them, or none for a term
 * given without charge or brought by an import. A holding's last paid day is the latest last day of its
 * spans. Only ever added, through {@see RecurringItems}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $recurring_item_id
 * @property string $starts_on The first day paid for, `Y-m-d`.
 * @property string $ends_on The last day paid for, `Y-m-d`.
 * @property ?int $invoice_line_id The line that paid for it; null for a term given without charge or brought by an import.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('recurring_item_periods')]
#[Fillable(['recurring_item_id', 'starts_on', 'ends_on', 'invoice_line_id'])]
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
            'recurring_item_id' => AuditReference::toRecord(RecurringItem::class),
            'invoice_line_id' => AuditReference::toRecord(InvoiceLine::class),
        ];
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
