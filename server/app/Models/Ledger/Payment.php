<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Http\Resources\Ledger\LedgerPayment as LedgerPaymentResource;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Ledger\Ledger;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Money a payer paid (docs/design.md PAY-5, PAY-12, PAY-16): how, through which plugin where it came
 * through one, the system's own reference for it, the amount, the day it was received, a note and the
 * admin who recorded it by hand. What it paid is its {@see PaymentAllocation} rows; what it paid
 * beyond what was owed is a {@see Credit} that names it. The reference is unique, so the same payment
 * recorded twice is recorded once. Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payer_person_id Who paid.
 * @property ?string $payer_legal_name The payer's legal name as it was when the row was written, never changed afterwards; null for a row written without it, before the name was kept or by older code while an update finishes, which is read with the person's legal name as it is now.
 * @property LedgerPaymentMethod $method
 * @property ?string $plugin The public id of the plugin it came through; null for one made outside.
 * @property string $reference The system's own reference for it: the charge's id for a plugin's, a random id for one made outside.
 * @property int $amount In minor units, above nothing.
 * @property string $currency
 * @property string $received_on The day it was received, `Y-m-d` in the organization's time zone.
 * @property ?string $note
 * @property ?int $recorded_by_person_id The admin who recorded it by hand; null for one the system recorded.
 * @property ?int $recorded_by_integration_key_id The integration key that recorded it by hand, where a key called alone; null otherwise.
 * @property bool $brought_by_import Whether an import brought it (MIG-22).
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('payments')]
#[Fillable(['payer_person_id', 'payer_legal_name', 'method', 'plugin', 'reference', 'amount', 'currency', 'received_on', 'note', 'recorded_by_person_id', 'recorded_by_integration_key_id', 'brought_by_import'])]
final class Payment extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. Nothing of the ledger is secret: amounts, days and words are ordinary,
     * and who a row belongs to is a reference. The payer's legal name the row keeps is kept apart, as the
     * person's own is.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'payer_person_id' => AuditClass::Ordinary,
            'payer_legal_name' => AuditClass::Sensitive,
            'method' => AuditClass::Ordinary,
            'plugin' => AuditClass::Ordinary,
            'reference' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'received_on' => AuditClass::Ordinary,
            'note' => AuditClass::Ordinary,
            'recorded_by_person_id' => AuditClass::Ordinary,
            'recorded_by_integration_key_id' => AuditClass::Ordinary,
            'brought_by_import' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The payer's legal name a payment keeps is a field of its payer, read in the trail by whoever may see it
     * on the payment (AUD-7, AUD-9, MEM-13).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(['payer_legal_name' => [new PersonField(LedgerPaymentResource::class, 'payerLegalName')]], 'payer_person_id');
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
            'recorded_by_person_id' => AuditReference::toRecord(Person::class),
            'recorded_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
        return ['payer_person_id', 'recorded_by_person_id'];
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
            'method' => LedgerPaymentMethod::class,
            'amount' => 'integer',
            'recorded_by_person_id' => 'integer',
            'recorded_by_integration_key_id' => 'integer',
            'brought_by_import' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
