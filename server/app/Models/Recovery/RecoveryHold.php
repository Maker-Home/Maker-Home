<?php

declare(strict_types=1);

namespace App\Models\Recovery;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Recovery\RecoveryHolds;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's hold of a case's sequence, for a hardship or for a promise to pay by a day
 * (PAY-26): while it is in force, no step of the case is sent and the case is not retried by itself. It is
 * in force while it is not released and its day, where it has one, has not passed. Its release is written
 * on it, once, with who released it. Written only through {@see RecoveryHolds}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $recovery_case_id
 * @property ?int $held_by_person_id The admin who held it; null where an integration key held it.
 * @property ?int $held_by_integration_key_id The integration key that held it, where a key called alone; null otherwise.
 * @property string $reason Why, as the admin wrote it.
 * @property ?string $expected_payment_on The day the payer promised to pay by, `Y-m-d`; null for a hold with no day.
 * @property CarbonImmutable $held_at
 * @property ?int $released_by_person_id The admin who released it; null while it holds.
 * @property ?int $released_by_integration_key_id The integration key that released it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $released_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('recovery_holds')]
#[Fillable(['recovery_case_id', 'held_by_person_id', 'held_by_integration_key_id', 'reason', 'expected_payment_on', 'held_at', 'released_by_person_id', 'released_by_integration_key_id', 'released_at'])]
final class RecoveryHold extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, and who held and released it are references.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'recovery_case_id' => AuditClass::Ordinary,
            'held_by_person_id' => AuditClass::Ordinary,
            'held_by_integration_key_id' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'expected_payment_on' => AuditClass::Ordinary,
            'held_at' => AuditClass::Ordinary,
            'released_by_person_id' => AuditClass::Ordinary,
            'released_by_integration_key_id' => AuditClass::Ordinary,
            'released_at' => AuditClass::Ordinary,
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
            'held_by_person_id' => AuditReference::toRecord(Person::class),
            'held_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'released_by_person_id' => AuditReference::toRecord(Person::class),
            'released_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a hold on a recovery case through its case (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'recovery_case_id';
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
            'held_by_person_id' => 'integer',
            'held_by_integration_key_id' => 'integer',
            'held_at' => 'immutable_datetime',
            'released_by_person_id' => 'integer',
            'released_by_integration_key_id' => 'integer',
            'released_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
