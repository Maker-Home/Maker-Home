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
 * How much of one line one source paid (docs/design.md PAY-5, PAY-33, PAY-34): a payment, a credit of
 * the payer's, or a line of the same invoice that gives back. A payment pays lines and not invoices,
 * so each line of one charge can be put right by itself. Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $invoice_line_id The line paid.
 * @property ?int $payment_id
 * @property ?int $credit_id
 * @property ?int $from_line_id The line below nothing that paid it.
 * @property int $amount In minor units, above nothing.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('payment_allocations')]
#[Fillable(['invoice_line_id', 'payment_id', 'credit_id', 'from_line_id', 'amount'])]
final class PaymentAllocation extends Model implements AuditedRecord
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
            'payment_id' => AuditClass::Ordinary,
            'credit_id' => AuditClass::Ordinary,
            'from_line_id' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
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
            'payment_id' => AuditReference::toRecord(Payment::class),
            'credit_id' => AuditReference::toRecord(Credit::class),
            'from_line_id' => AuditReference::toRecord(InvoiceLine::class),
        ];
    }

    /**
     * The trail names an allocation through the payment it applies (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'payment_id';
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
            'payment_id' => 'integer',
            'credit_id' => 'integer',
            'from_line_id' => 'integer',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
