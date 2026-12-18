<?php

declare(strict_types=1);

namespace App\Models\Recovery;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Recovery\RecoveryClosures;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's closing of a case of a failed payment, with the reason (docs/design.md PAY-22): the one fact
 * of where a case stands that is stored, since nothing else records it. A case is closed once. Kept as it
 * was written. Written only through {@see RecoveryClosures}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $recovery_case_id
 * @property ?int $closed_by_person_id The admin who closed it; null where an integration key closed it.
 * @property ?int $closed_by_integration_key_id The integration key that closed it, where a key called alone; null otherwise.
 * @property string $reason Why, as the admin wrote it.
 * @property CarbonImmutable $closed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('recovery_closures')]
#[Fillable(['recovery_case_id', 'closed_by_person_id', 'closed_by_integration_key_id', 'reason', 'closed_at'])]
final class RecoveryClosure extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, and who closed it is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'recovery_case_id' => AuditClass::Ordinary,
            'closed_by_person_id' => AuditClass::Ordinary,
            'closed_by_integration_key_id' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'closed_at' => AuditClass::Ordinary,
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
            'recovery_case_id' => AuditReference::toRecord(RecoveryCase::class),
            'closed_by_person_id' => AuditReference::toRecord(Person::class),
            'closed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a closure of a recovery case through its case (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'recovery_case_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['closed_by_person_id'];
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
            'recovery_case_id' => 'integer',
            'closed_by_person_id' => 'integer',
            'closed_by_integration_key_id' => 'integer',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
