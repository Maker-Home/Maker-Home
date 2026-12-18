<?php

declare(strict_types=1);

namespace App\Models\PaymentReports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\PaymentReports\Disputes;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A note an admin wrote of a dispute (docs/design.md PAY-11): what was sent to the payment company, what
 * the payer said. Kept as written; written only through {@see Disputes}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $dispute_id
 * @property ?int $written_by_person_id The admin who wrote it; null where an integration key wrote it.
 * @property ?int $written_by_integration_key_id The integration key that wrote it, where a key called alone; null otherwise.
 * @property string $words
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('dispute_notes')]
#[Fillable(['dispute_id', 'written_by_person_id', 'written_by_integration_key_id', 'words'])]
final class DisputeNote extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'dispute_id' => AuditClass::Ordinary,
            'written_by_person_id' => AuditClass::Ordinary,
            'written_by_integration_key_id' => AuditClass::Ordinary,
            'words' => AuditClass::Ordinary,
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
            'dispute_id' => AuditReference::toRecord(Dispute::class),
            'written_by_person_id' => AuditReference::toRecord(Person::class),
            'written_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a note on a dispute through its dispute (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'dispute_id';
    }

    /**
     * The column that names a person, which a merge moves (MEM-14).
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
            'dispute_id' => 'integer',
            'written_by_person_id' => 'integer',
            'written_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
