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
 * The treasurer's decision to let a credit awaiting a decision be spent (docs/design.md PAY-41, PAY-54): the
 * credit, why, and the admin who released it. Released, the credit is the payer's to spend as any other, and
 * it no longer awaits. One for a credit at most. Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $credit_id The credit it releases, which awaited a decision.
 * @property string $reason
 * @property ?int $released_by_person_id The admin who released it; null where an integration key released it.
 * @property ?int $released_by_integration_key_id The integration key that released it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('credit_releases')]
#[Fillable(['credit_id', 'reason', 'released_by_person_id', 'released_by_integration_key_id'])]
final class CreditRelease extends Model implements AuditedRecord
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
            'credit_id' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'released_by_person_id' => AuditClass::Ordinary,
            'released_by_integration_key_id' => AuditClass::Ordinary,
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
            'credit_id' => AuditReference::toRecord(Credit::class),
            'released_by_person_id' => AuditReference::toRecord(Person::class),
            'released_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a release of credit through its credit (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'credit_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['released_by_person_id'];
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
            'credit_id' => 'integer',
            'released_by_person_id' => 'integer',
            'released_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
