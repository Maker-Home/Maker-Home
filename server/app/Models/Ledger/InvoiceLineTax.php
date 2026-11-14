<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\Ledger\Ledger;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One tax on a line (docs/design.md PAY-66, PAY-68, PAY-69): its name and rate as the tax table had
 * them on the day it was worked out, and its amount, rounded on its own. A refund gives the tax back
 * with the amount it belonged to. Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $invoice_line_id
 * @property int $position Its place among the line's taxes.
 * @property string $name
 * @property int $rate_millionths Its rate, a whole count of millionths: 7.5% is 75000.
 * @property int $amount Its amount, in minor units, with the sign of the line's price.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('invoice_line_taxes')]
#[Fillable(['invoice_line_id', 'position', 'name', 'rate_millionths', 'amount'])]
final class InvoiceLineTax extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. Nothing of the ledger is secret or kept apart: amounts, days and words
     * are ordinary, and who a row belongs to is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'invoice_line_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'rate_millionths' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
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
            'invoice_line_id' => AuditReference::toRecord(InvoiceLine::class),
        ];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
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
            'invoice_line_id' => 'integer',
            'position' => 'integer',
            'rate_millionths' => 'integer',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
