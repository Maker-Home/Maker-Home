<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Ledger\Ledger;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A void, or an amount waived, of part or all of what one line charges (docs/design.md PAY-5, P7): the line is
 * never changed, and this row names it, with the amount, the reason and the admin who made it. Written
 * only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $invoice_line_id
 * @property LedgerAdjustmentType $type
 * @property int $amount How much of what the line charges it takes away, in minor units, above nothing.
 * @property string $reason
 * @property ?int $made_by_person_id The admin who made it; null for the system.
 * @property ?int $made_by_integration_key_id The integration key that made it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('invoice_adjustments')]
#[Fillable(['invoice_line_id', 'type', 'amount', 'reason', 'made_by_person_id', 'made_by_integration_key_id'])]
final class InvoiceAdjustment extends Model implements AuditedRecord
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
            'type' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'made_by_integration_key_id' => AuditClass::Ordinary,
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
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
        return ['made_by_person_id'];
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
            'type' => LedgerAdjustmentType::class,
            'amount' => 'integer',
            'made_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
