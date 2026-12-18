<?php

declare(strict_types=1);

namespace App\Models\IdentityChecks;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One identity check (docs/design.md MEM-18): a person's identity document looked at in person, its type,
 * who looked at it and when. Nothing the document says of the person is kept, and no image of it. A check
 * is kept as it was written, never changed and never removed; a merge alone moves the people it names.
 * Written only through {@see IdentityChecks}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose document it was.
 * @property IdentityDocumentType $document_type
 * @property ?int $checked_by_person_id Who looked at it; null where an integration key recorded it.
 * @property ?int $checked_by_integration_key_id The integration key that recorded it, where a key called alone; null where an admin did.
 * @property CarbonImmutable $checked_at When.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('identity_checks')]
#[Fillable(['person_id', 'document_type', 'checked_by_person_id', 'checked_by_integration_key_id', 'checked_at'])]
final class IdentityCheck extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, since nothing the document says is kept.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'document_type' => AuditClass::Ordinary,
            'checked_by_person_id' => AuditClass::Ordinary,
            'checked_by_integration_key_id' => AuditClass::Ordinary,
            'checked_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the person whose document it was, and who checked it.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'person_id' => AuditReference::toRecord(Person::class),
            'checked_by_person_id' => AuditReference::toRecord(Person::class),
            'checked_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names an ID check through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id', 'checked_by_person_id'];
    }

    /**
     * The row key of the person it belongs to: whose document it was.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'person_id' => 'integer',
            'document_type' => IdentityDocumentType::class,
            'checked_by_person_id' => 'integer',
            'checked_by_integration_key_id' => 'integer',
            'checked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
