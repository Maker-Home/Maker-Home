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
use App\Services\Recovery\RecoveryCaseNotes;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A note an admin wrote on a case of a failed payment (docs/design.md PAY-26): its words, and whether it
 * records a personal contact with the payer. A note is one record for both, so the last contact is the
 * newest note that records one. Kept as it was written. Written only through {@see RecoveryCaseNotes}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $recovery_case_id
 * @property ?int $written_by_person_id The admin who wrote it; null where an integration key wrote it.
 * @property ?int $written_by_integration_key_id The integration key that wrote it, where a key called alone; null otherwise.
 * @property string $words What the admin wrote.
 * @property bool $contact Whether it records a personal contact with the payer.
 * @property CarbonImmutable $written_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('recovery_case_notes')]
#[Fillable(['recovery_case_id', 'written_by_person_id', 'written_by_integration_key_id', 'words', 'contact', 'written_at'])]
final class RecoveryCaseNote extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, and who wrote it is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'recovery_case_id' => AuditClass::Ordinary,
            'written_by_person_id' => AuditClass::Ordinary,
            'written_by_integration_key_id' => AuditClass::Ordinary,
            'words' => AuditClass::Ordinary,
            'contact' => AuditClass::Ordinary,
            'written_at' => AuditClass::Ordinary,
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
            'written_by_person_id' => AuditReference::toRecord(Person::class),
            'written_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a note on a recovery case through its case (AUD-7).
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
        return ['written_by_person_id'];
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
            'written_by_person_id' => 'integer',
            'written_by_integration_key_id' => 'integer',
            'contact' => 'boolean',
            'written_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
