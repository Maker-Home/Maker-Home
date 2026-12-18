<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Ledger\Payment;
use App\Models\People\WritesMoments;
use App\Services\Imports\ImportedPaymentDetails;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What an import source gave of a payment it brought beyond what the ledger keeps (docs/design.md MIG-2,
 * PAY-1): the payment company's own id for it and the card's last four digits, each where the source has
 * them, and what the source had allocated it to when it was brought. One for a payment at most. Written only through {@see ImportedPaymentDetails}; a later run
 * brings either fact where the source gives it afresh.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payment_id The payment the import brought.
 * @property ?string $provider_reference The payment company's own id for it; null where the source has none.
 * @property ?string $card_last_digits The card's last four digits; null where the source has none.
 * @property ?list<array{0: string, 1: ?int}> $source_allocations The source's ids of the invoices it paid when it was brought, in order, each with the amount allocated to it in minor units where the source gave one; null for a payment brought before this was kept.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('imported_payment_details')]
#[Fillable(['payment_id', 'provider_reference', 'card_last_digits', 'source_allocations'])]
final class ImportedPaymentDetail extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. A company's id names nobody. The last four digits of a card say
     * something of the payer, so they are sensitive (AUD-9); the record names no person and no answer
     * gives them, so their values in the trail are shown to nobody (R159).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'payment_id' => AuditClass::Ordinary,
            'provider_reference' => AuditClass::Ordinary,
            'card_last_digits' => AuditClass::Sensitive,
            'source_allocations' => AuditClass::Ordinary,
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
            'payment_id' => AuditReference::toRecord(Payment::class),
        ];
    }

    /**
     * The trail names an imported payment's details through the payment (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'payment_id';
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
            'payment_id' => 'integer',
            'source_allocations' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
