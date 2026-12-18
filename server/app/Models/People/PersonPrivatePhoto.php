<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\People\PersonPrivatePhotos;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's private photo (docs/design.md MEM-13, MEM-18): the picture the organization takes of the
 * person in person, kept through the stored files under the purpose {@see PersonPrivatePhotos::PURPOSE}.
 * A person has at most one, and a second replaces the first. Nothing removes it: the person does not, no
 * admin does, and it stays when the person leaves. Only a merge that keeps the other person's removes it,
 * its file first. It belongs to its person, and is given to the person and to the admins who see their
 * record, and, on a session's roster, to the session's instructors.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose photo it is.
 * @property CarbonImmutable $taken_at When the picture on record now was taken.
 * @property ?int $taken_by_person_id Who set the picture on record now; null for one set with no person calling, or before this was kept.
 * @property ?int $taken_by_integration_key_id The integration key that took it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('person_private_photos')]
#[Fillable(['person_id', 'taken_by_person_id', 'taken_by_integration_key_id', 'taken_at'])]
final class PersonPrivatePhoto extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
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
            'person_id' => AuditClass::Ordinary,
            'taken_by_person_id' => AuditClass::Ordinary,
            'taken_by_integration_key_id' => AuditClass::Ordinary,
            'taken_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The person whose photo it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'person_id' => AuditReference::toRecord(Person::class),
            'taken_by_person_id' => AuditReference::toRecord(Person::class),
            'taken_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a private photo through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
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
            'taken_by_person_id' => 'integer',
            'taken_by_integration_key_id' => 'integer',
            'taken_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
