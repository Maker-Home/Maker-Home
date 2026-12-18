<?php

declare(strict_types=1);

namespace App\Models\Payments;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\WritesMoments;
use App\Services\Payments\Charger;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of an invoice a charge pays, and how much of it, in the order the charge pays them (docs/design.md
 * PAY-33, PAY-34): one charge can carry dues and a service, and each can then be put right by itself.
 * Written once, with its charge, through {@see Charger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $charge_id
 * @property int $invoice_line_id
 * @property int $position Its place in the charge, from 0.
 * @property int $amount What the charge pays of the line, in minor units, above nothing.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('charge_lines')]
#[Fillable(['charge_id', 'invoice_line_id', 'position', 'amount'])]
final class ChargeLine extends Model implements AuditedRecord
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
            'charge_id' => AuditClass::Ordinary,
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
            'charge_id' => AuditReference::toRecord(Charge::class),
            'invoice_line_id' => AuditReference::toRecord(InvoiceLine::class),
        ];
    }

    /**
     * The trail names a line of a charge through its charge (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'charge_id';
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
            'charge_id' => 'integer',
            'invoice_line_id' => 'integer',
            'position' => 'integer',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
