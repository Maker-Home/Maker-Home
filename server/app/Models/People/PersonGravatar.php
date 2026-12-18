<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\PersonGravatars;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's last lookup of their Gravatar (docs/design.md MEM-13): the record the picture found belongs
 * to, kept through the stored files under the purpose {@see PersonGravatars::PURPOSE}. A person has at
 * most one. A row with no file is the answer that the service had no picture. It is removed only after
 * its file ({@see PersonGravatars}). The hash of the address asked is kept so a changed address is asked
 * again; the trail says it changed and never holds it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose picture it is.
 * @property string $address_hash The SHA-256, in hex, of the trimmed, lower-cased address that was asked.
 * @property ?string $picture_sha256 The SHA-256, in hex, of the picture kept; null where the service had none.
 * @property CarbonImmutable $checked_at When the service was last asked.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('person_gravatars')]
#[Fillable(['person_id', 'address_hash', 'picture_sha256', 'checked_at'])]
final class PersonGravatar extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the hash of the address is a secret, so no entry holds it. When the
     * service was last asked is excluded: it is bookkeeping of the lookup, which the record's other fields say.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'address_hash' => AuditClass::Secret,
            'picture_sha256' => AuditClass::Ordinary,
            'checked_at' => AuditClass::Excluded,
        ];
    }

    /**
     * The person whose picture it is.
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names the row through its person (AUD-7).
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
            'checked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
