<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Ledger\LedgerExternalMethod;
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
 * An admin's order to pay a payer's credit out to them outside the system (docs/design.md PAY-41): the
 * amount, how it is paid and a note. Nothing is written to the ledger by the order: the credit is
 * spent when the payout is confirmed, by a {@see CreditPayout} that names it. Written only through
 * {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payer_person_id Whose credit is paid out.
 * @property int $amount In minor units, above nothing.
 * @property string $currency
 * @property LedgerExternalMethod $method
 * @property ?string $note
 * @property ?int $ordered_by_person_id The admin who ordered it; null where an integration key ordered it.
 * @property ?int $ordered_by_integration_key_id The integration key that ordered it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('credit_payout_orders')]
#[Fillable(['payer_person_id', 'amount', 'currency', 'method', 'note', 'ordered_by_person_id', 'ordered_by_integration_key_id'])]
final class CreditPayoutOrder extends Model implements AuditedRecord, RecordOfPerson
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
            'method' => AuditClass::Ordinary,
            'note' => AuditClass::Ordinary,
            'ordered_by_person_id' => AuditClass::Ordinary,
            'ordered_by_integration_key_id' => AuditClass::Ordinary,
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
            'ordered_by_person_id' => AuditReference::toRecord(Person::class),
            'ordered_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
        return ['payer_person_id', 'ordered_by_person_id'];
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
            'method' => LedgerExternalMethod::class,
            'ordered_by_person_id' => 'integer',
            'ordered_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
