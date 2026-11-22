<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Ledger\Ledger;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An amount in a payer's favor (docs/design.md PAY-41, PAY-42): why, the payment or the line it came
 * from, and the line it gives back of where a void gave back what was paid of a line. Each use of it is a {@see PaymentAllocation} or a {@see CreditPayout}; what is left of a
 * payer's credit is worked out from them when asked. A credit awaiting a decision is a payment whose
 * handlers could not take it, kept for the treasurer to decide on, and is not spent by itself. Written
 * only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payer_person_id
 * @property int $amount In minor units, above nothing.
 * @property string $currency
 * @property string $reason
 * @property ?int $from_payment_id The payment it is left of.
 * @property ?int $from_line_id The line below nothing it is left of.
 * @property ?int $given_back_of_line_id The line whose paid money it gives back, when that line was voided.
 * @property bool $awaiting_decision Whether it waits for the treasurer's decision, and is not spent until then.
 * @property bool $brought_by_import Whether an import brought it (MIG-22).
 * @property ?string $source_record The record elsewhere the system gave it for, once, such as a referral; null for every other credit.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('credits')]
#[Fillable(['payer_person_id', 'amount', 'currency', 'reason', 'from_payment_id', 'from_line_id', 'given_back_of_line_id', 'awaiting_decision', 'brought_by_import', 'source_record'])]
final class Credit extends Model implements AuditedRecord, RecordOfPerson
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
            'payer_person_id' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'from_payment_id' => AuditClass::Ordinary,
            'from_line_id' => AuditClass::Ordinary,
            'given_back_of_line_id' => AuditClass::Ordinary,
            'awaiting_decision' => AuditClass::Ordinary,
            'brought_by_import' => AuditClass::Ordinary,
            'source_record' => AuditClass::Ordinary,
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
            'payer_person_id' => AuditReference::toRecord(Person::class),
            'from_payment_id' => AuditReference::toRecord(Payment::class),
            'from_line_id' => AuditReference::toRecord(InvoiceLine::class),
            'given_back_of_line_id' => AuditReference::toRecord(InvoiceLine::class),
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
        return ['payer_person_id'];
    }

    /**
     * The row key of the person it belongs to: its payer.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->payer_person_id;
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
            'payer_person_id' => 'integer',
            'amount' => 'integer',
            'from_payment_id' => 'integer',
            'from_line_id' => 'integer',
            'given_back_of_line_id' => 'integer',
            'awaiting_decision' => 'boolean',
            'brought_by_import' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
