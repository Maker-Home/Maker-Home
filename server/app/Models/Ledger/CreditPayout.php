<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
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
 * The confirmation that a credit payout was made (docs/design.md PAY-41, SEC-59): it spends the
 * payer's credit by its order's amount, and names the admin who confirmed it. One for an order at
 * most. Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $credit_payout_order_id
 * @property ?int $confirmed_by_person_id The admin who confirmed it; null where an integration key confirmed it.
 * @property ?int $confirmed_by_integration_key_id The integration key that confirmed it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('credit_payouts')]
#[Fillable(['credit_payout_order_id', 'confirmed_by_person_id', 'confirmed_by_integration_key_id'])]
final class CreditPayout extends Model implements AuditedRecord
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
            'credit_payout_order_id' => AuditClass::Ordinary,
            'confirmed_by_person_id' => AuditClass::Ordinary,
            'confirmed_by_integration_key_id' => AuditClass::Ordinary,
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
            'credit_payout_order_id' => AuditReference::toRecord(CreditPayoutOrder::class),
            'confirmed_by_person_id' => AuditReference::toRecord(Person::class),
            'confirmed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a payout of credit through its request (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'credit_payout_order_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['confirmed_by_person_id'];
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
            'credit_payout_order_id' => 'integer',
            'confirmed_by_person_id' => 'integer',
            'confirmed_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
