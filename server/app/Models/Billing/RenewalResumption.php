<?php

declare(strict_types=1);

namespace App\Models\Billing;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Billing\RenewalResumptions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's resumption of a membership's renewal that a term given back held (docs/design.md PAY-6,
 * PAY-10): from then on a term refunded or voided before it holds the renewal no more. Rows are only
 * added, and the newest row of a membership is the one a hold counts from. Kept as it was written.
 * Written and read only through {@see RenewalResumptions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id The membership.
 * @property ?int $resumed_by_person_id The admin who resumed it; null where an integration key resumed it.
 * @property ?int $resumed_by_integration_key_id The integration key that resumed it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at When it was resumed.
 * @property CarbonImmutable $updated_at
 */
#[Table('renewal_resumptions')]
#[Fillable(['membership_id', 'resumed_by_person_id', 'resumed_by_integration_key_id'])]
final class RenewalResumption extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. A resumption is no secret, and who made it is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
            'resumed_by_person_id' => AuditClass::Ordinary,
            'resumed_by_integration_key_id' => AuditClass::Ordinary,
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
            'membership_id' => AuditReference::toRecord(Membership::class),
            'resumed_by_person_id' => AuditReference::toRecord(Person::class),
            'resumed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a resumption of renewals through its membership (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'membership_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['resumed_by_person_id'];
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
            'membership_id' => 'integer',
            'resumed_by_person_id' => 'integer',
            'resumed_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
