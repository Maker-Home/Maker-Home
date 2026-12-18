<?php

declare(strict_types=1);

namespace App\Models\PaymentReports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\WritesMoments;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What an order to give money back gives back of one line its payment paid (docs/design.md PAY-10,
 * PAY-69): the line and the amount, tax included, in order. The ledger splits it between the line's price
 * and its taxes when the money went back. Kept as written; written only through {@see RefundOrders}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $refund_order_id
 * @property int $invoice_line_id
 * @property int $position
 * @property int $amount In minor units, tax included, above nothing.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('refund_order_lines')]
#[Fillable(['refund_order_id', 'invoice_line_id', 'position', 'amount'])]
final class RefundOrderLine extends Model implements AuditedRecord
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
            'refund_order_id' => AuditClass::Ordinary,
            'invoice_line_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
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
            'refund_order_id' => AuditReference::toRecord(RefundOrder::class),
            'invoice_line_id' => AuditReference::toRecord(InvoiceLine::class),
        ];
    }

    /**
     * The trail names a line of a refund request through its refund request (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'refund_order_id';
    }

    /**
     * It names no person.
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
            'refund_order_id' => 'integer',
            'invoice_line_id' => 'integer',
            'position' => 'integer',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
