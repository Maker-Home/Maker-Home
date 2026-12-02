<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\PaymentReports\Dispute;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Ledger\Ledger;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Money of one payment given back (docs/design.md PAY-10, PAY-11, PAY-69): the system's own reference for
 * it, why, the admin who made it, the dispute it answers, and the day the money went back where it was
 * recorded by hand. What went back of each line, and of each tax with the amount it belonged to, is its
 * {@see RefundLine} rows; what it took back of a credit the payment left is its {@see RefundCredit} rows;
 * what neither could take is its amount not applied, so money that went back is always recorded whole. A
 * refund moves no paid-through day by itself (R164).
 * Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payment_id
 * @property string $reference The system's own reference for it, unique, so the same refund recorded twice is recorded once.
 * @property string $reason
 * @property ?int $made_by_person_id The admin who made it; null for one the system recorded.
 * @property ?int $made_by_integration_key_id The integration key that made it, where a key called alone; null otherwise.
 * @property ?int $dispute_id The dispute it answers: a lost one, or one an admin named; null for none.
 * @property int $unapplied_amount What went back that neither the payment's lines nor its credit could take, in minor units.
 * @property ?string $given_back_on The day the money went back, `Y-m-d`, where an admin recorded it by hand or an import brought it; null otherwise.
 * @property bool $brought_by_import Whether an import brought it, as the source's word (R498).
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('refunds')]
#[Fillable(['payment_id', 'reference', 'reason', 'made_by_person_id', 'made_by_integration_key_id', 'dispute_id', 'unapplied_amount', 'given_back_on', 'brought_by_import'])]
final class Refund extends Model implements AuditedRecord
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
            'reference' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'made_by_integration_key_id' => AuditClass::Ordinary,
            'dispute_id' => AuditClass::Ordinary,
            'unapplied_amount' => AuditClass::Ordinary,
            'given_back_on' => AuditClass::Ordinary,
            'brought_by_import' => AuditClass::Ordinary,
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
            'payment_id' => AuditReference::toRecord(Payment::class),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'dispute_id' => AuditReference::toRecord(Dispute::class),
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
            'payment_id' => 'integer',
            'made_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'dispute_id' => 'integer',
            'unapplied_amount' => 'integer',
            'brought_by_import' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
