<?php

declare(strict_types=1);

namespace App\Models\Checkouts;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\WritesMoments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One invoice line a checkout pays, with the part of it fixed when the checkout was begun, so the charge
 * its completion orders is for the amount the plugin was begun with (PAY-16, docs/design.md section 8.2).
 * Written once, when the checkout is begun.
 *
 * @property int $id
 * @property string $public_id
 * @property int $checkout_id
 * @property int $invoice_line_id
 * @property int $position Its place among the checkout's lines, from 0.
 * @property int $amount In minor units, above nothing.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('checkout_lines')]
#[Fillable(['checkout_id', 'invoice_line_id', 'position', 'amount'])]
final class CheckoutLine extends Model implements AuditedRecord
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
            'checkout_id' => AuditClass::Ordinary,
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
            'checkout_id' => AuditReference::toRecord(Checkout::class),
            'invoice_line_id' => AuditReference::toRecord(InvoiceLine::class),
        ];
    }

    /**
     * The trail names a line of a checkout through its checkout (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'checkout_id';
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
            'checkout_id' => 'integer',
            'invoice_line_id' => 'integer',
            'position' => 'integer',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
