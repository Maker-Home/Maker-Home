<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\InstructorPay\PersonPayments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The void of a person payment recorded by mistake (docs/design.md INS-6, P7): why, and who voided
 * it, a person or an integration key. The payment stays as it was written and is still shown, as voided;
 * its lines of earnings are worked out as owed again. At most one for a payment. Kept as written; a merge
 * moves who voided it. Written only through {@see PersonPayments}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_payment_id
 * @property string $reason Why, in the words of who voided it.
 * @property ?int $voided_by_person_id The person who voided it; null where a key did.
 * @property ?int $voided_by_integration_key_id The integration key that voided it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at When it was voided.
 * @property CarbonImmutable $updated_at
 */
#[Table('person_payment_voids')]
#[Fillable(['person_payment_id', 'reason', 'voided_by_person_id', 'voided_by_integration_key_id'])]
final class PersonPaymentVoid extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'person_payment_id', 'reason', 'voided_by_person_id', 'voided_by_integration_key_id'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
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
            'person_payment_id' => AuditReference::toRecord(PersonPayment::class),
            'voided_by_person_id' => AuditReference::toRecord(Person::class),
            'voided_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a void of a payment to a person through its payment (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_payment_id';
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
            'person_payment_id' => 'integer',
            'voided_by_person_id' => 'integer',
            'voided_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
