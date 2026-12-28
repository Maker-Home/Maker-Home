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
 * The void of a payment an import brought whose record the source deleted (PAY-5, MIG-3): it names the
 * payment, why, and who voided it, the system naming nobody. Voided, the payment pays nothing: its
 * allocations stay as rows and count for nothing, and the credit it left reads void with it. One for a
 * payment at most. Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payment_id The payment it voids.
 * @property string $reason
 * @property ?int $voided_by_person_id The person who voided it; null for the system, and where an integration key voided it.
 * @property ?int $voided_by_integration_key_id The integration key that voided it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('payment_voids')]
#[Fillable(['payment_id', 'reason', 'voided_by_person_id', 'voided_by_integration_key_id'])]
final class PaymentVoid extends Model implements AuditedRecord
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
            'payment_id' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'voided_by_person_id' => AuditClass::Ordinary,
            'voided_by_integration_key_id' => AuditClass::Ordinary,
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
            'voided_by_person_id' => AuditReference::toRecord(Person::class),
            'voided_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a payment's void through its payment (AUD-7).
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
        return ['voided_by_person_id'];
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
            'voided_by_person_id' => 'integer',
            'voided_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
